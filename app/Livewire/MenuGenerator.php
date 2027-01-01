<?php

namespace App\Livewire;

use App\Enums\AiRequestStatus;
use App\Enums\AiRequestType;
use App\Enums\MealType;
use App\Jobs\GenerateWeeklyMenu;
use App\Livewire\Concerns\BelongsToHousehold;
use App\Models\AiRequest;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\Recipe;
use App\Services\Ai\ClaudeClient;
use App\Services\Ai\MenuPlanner;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class MenuGenerator extends Component
{
    use BelongsToHousehold;

    public const KEEP_SUGGESTION = 'suggestion';

    public bool $showModal = false;

    #[Locked]
    public string $weekStart = '';

    public string $notes = '';

    #[Locked]
    public ?int $aiRequestId = null;

    /**
     * @var array<string, array{slot: string, recipe_id: ?int, name: string, ingredients: array<int, string>, reason: string}>
     */
    #[Locked]
    public array $suggestions = [];

    /**
     * Choice per slot: "suggestion", a recipe id, or an empty string to leave it empty.
     *
     * @var array<string, string>
     */
    public array $choices = [];

    public ?string $errorMessage = null;

    #[On('open-menu-generator')]
    public function open(string $weekStart): void
    {
        $this->reset('notes', 'aiRequestId', 'suggestions', 'choices', 'errorMessage');
        $this->weekStart = $weekStart;
        $this->showModal = true;

        $openRequest = AiRequest::latestOpen($this->householdId(), AiRequestType::WeeklyMenu);

        if ($openRequest?->payload['week_start'] === $weekStart) {
            $this->notes = $openRequest->payload['notes'] ?? '';
            $this->aiRequestId = $openRequest->id;
            $this->checkRequest();
        }
    }

    /**
     * @return array<int, string>
     */
    #[Computed]
    public function emptySlots(): array
    {
        if ($this->weekStart === '') {
            return [];
        }

        return MenuPlanner::emptySlots($this->householdId(), $this->weekStart, $this->mealTypes());
    }

    /**
     * @return Collection<string, Collection<int, Recipe>>
     */
    #[Computed]
    public function recipesByType(): Collection
    {
        return Recipe::where('household_id', $this->householdId())
            ->orderBy('name')
            ->get(['id', 'name', 'type'])
            ->groupBy(fn (Recipe $recipe) => $recipe->type->value);
    }

    public function generate(): void
    {
        $this->validate(['notes' => 'nullable|string|max:500']);
        $this->errorMessage = null;

        if (! ClaudeClient::isConfigured()) {
            $this->errorMessage = 'Falta configurar la clau de l\'API de Claude.';

            return;
        }

        if ($this->emptySlots === [] || $this->aiRequestId !== null) {
            return;
        }

        AiRequest::latestOpen($this->householdId(), AiRequestType::WeeklyMenu)?->consume();

        $aiRequest = AiRequest::create([
            'household_id' => $this->householdId(),
            'user_id' => auth()->id(),
            'type' => AiRequestType::WeeklyMenu,
            'status' => AiRequestStatus::Pending,
            'payload' => [
                'week_start' => $this->weekStart,
                'slots' => $this->emptySlots,
                'notes' => $this->notes,
                'rejected' => array_values(array_column($this->suggestions, 'name')),
            ],
        ]);

        $this->suggestions = [];
        $this->choices = [];
        $this->aiRequestId = $aiRequest->id;

        GenerateWeeklyMenu::dispatch($aiRequest);
    }

    public function checkRequest(): void
    {
        if ($this->aiRequestId === null) {
            return;
        }

        $aiRequest = AiRequest::where('household_id', $this->householdId())->find($this->aiRequestId);

        if ($aiRequest?->isPending()) {
            return;
        }

        $this->aiRequestId = null;

        if ($aiRequest?->status !== AiRequestStatus::Completed) {
            $this->errorMessage = $aiRequest->error ?? 'La proposta ha trigat massa. Torna-ho a provar.';
            $aiRequest?->consume();

            return;
        }

        $this->suggestions = collect($aiRequest->result['meals'])
            ->whereIn('slot', $this->emptySlots)
            ->keyBy('slot')
            ->all();
        $this->choices = array_fill_keys(array_keys($this->suggestions), self::KEEP_SUGGESTION);
    }

    public function apply(): void
    {
        DB::transaction(function () {
            foreach (array_intersect(array_keys($this->suggestions), $this->emptySlots) as $slot) {
                $recipeId = $this->resolveRecipeId($slot, (string) ($this->choices[$slot] ?? ''));

                if ($recipeId === null) {
                    continue;
                }

                [$date, $mealType] = MenuPlanner::parseSlot($slot);

                MenuItem::create([
                    'household_id' => $this->householdId(),
                    'user_id' => auth()->id(),
                    'date' => $date,
                    'meal_type' => $mealType,
                    'recipe_id' => $recipeId,
                ]);
            }
        });

        $this->discard();
        $this->dispatch('menu-updated');
    }

    public function discard(): void
    {
        AiRequest::latestOpen($this->householdId(), AiRequestType::WeeklyMenu)?->consume();

        $this->reset('suggestions', 'choices', 'notes', 'errorMessage');
        $this->showModal = false;
        unset($this->emptySlots);
    }

    public function render()
    {
        return view('livewire.menu-generator');
    }

    private function resolveRecipeId(string $slot, string $choice): ?int
    {
        $recipeType = MenuPlanner::parseSlot($slot)[1]->recipeType();
        $suggestion = $this->suggestions[$slot];
        $recipes = Recipe::where('household_id', $this->householdId())->where('type', $recipeType);

        if ($choice !== self::KEEP_SUGGESTION) {
            return $recipes->whereKey((int) $choice)->value('id');
        }

        if ($suggestion['recipe_id'] !== null) {
            return $recipes->whereKey($suggestion['recipe_id'])->value('id');
        }

        $existing = $recipes->get(['id', 'name'])
            ->first(fn (Recipe $recipe) => Str::lower($recipe->name) === Str::lower($suggestion['name']));

        if ($existing) {
            return $existing->id;
        }

        $recipe = Recipe::create([
            'household_id' => $this->householdId(),
            'user_id' => auth()->id(),
            'name' => $suggestion['name'],
            'type' => $recipeType,
        ]);

        $recipe->ingredientItems()->sync(array_map(
            fn (string $ingredient) => Ingredient::findOrCreateForHousehold($this->householdId(), $ingredient)->id,
            $suggestion['ingredients'],
        ));

        return $recipe->id;
    }

    /**
     * @return array<int, MealType>
     */
    private function mealTypes(): array
    {
        return auth()->user()->show_breakfast
            ? [MealType::Breakfast, MealType::Lunch, MealType::Dinner]
            : [MealType::Lunch, MealType::Dinner];
    }
}
