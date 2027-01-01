<?php

namespace App\Livewire;

use App\Enums\MealType;
use App\Livewire\Concerns\BelongsToHousehold;
use App\Models\MenuItem;
use App\Models\Recipe;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

class MealSlot extends Component
{
    use BelongsToHousehold;

    public string $date;

    public string $mealType;

    public bool $showSelector = false;

    public ?int $selectedRecipeId = null;

    public ?string $customText = null;

    public string $searchQuery = '';

    protected $listeners = ['selectorOpened' => 'handleSelectorOpened'];

    public function mount(string $date, MealType|string $mealType): void
    {
        $this->date = $date;
        $this->mealType = $mealType instanceof MealType ? $mealType->value : $mealType;

        $this->refreshFromMenu();
    }

    #[Computed]
    public function mealTypeEnum(): MealType
    {
        return MealType::from($this->mealType);
    }

    #[On('menu-updated')]
    public function refreshFromMenu(): void
    {
        $menuItem = $this->menuItem();

        $this->selectedRecipeId = $menuItem?->recipe_id;
        $this->customText = $menuItem?->custom_text;
        $this->showSelector = false;
        $this->searchQuery = '';
    }

    public function toggleSelector(): void
    {
        $wasOpen = $this->showSelector;
        $this->showSelector = ! $this->showSelector;

        // Clear search query when closing
        if (! $this->showSelector) {
            $this->searchQuery = '';
        }

        // If we're opening this selector, notify all other components to close
        if ($this->showSelector && ! $wasOpen) {
            $this->dispatch('selectorOpened', componentId: $this->getId());
        }
    }

    public function handleSelectorOpened($componentId): void
    {
        // Close this selector if it's not the one that just opened
        if ($componentId !== $this->getId() && $this->showSelector) {
            $this->showSelector = false;
            $this->searchQuery = '';
        }
    }

    public function selectRecipe(?int $recipeId): void
    {
        if ($recipeId === null) {
            $this->menuItem()?->delete();
        } else {
            $recipe = Recipe::where('household_id', $this->householdId())->findOrFail($recipeId);
            $this->assign(['recipe_id' => $recipe->id, 'custom_text' => null]);
        }

        $this->finishChange();
    }

    /**
     * Create a recipe with the searched name and plan it in this slot.
     */
    public function createRecipe(): void
    {
        $name = $this->validatedSearch();
        $recipeType = $this->mealTypeEnum->recipeType();

        $recipe = Recipe::where('household_id', $this->householdId())
            ->where('type', $recipeType)
            ->get(['id', 'name'])
            ->first(fn (Recipe $recipe) => Str::lower($recipe->name) === Str::lower($name))
            ?? Recipe::create([
                'household_id' => $this->householdId(),
                'user_id' => auth()->id(),
                'name' => $name,
                'type' => $recipeType,
            ]);

        $this->selectRecipe($recipe->id);
    }

    /**
     * Plan the searched text as it is, without creating a recipe.
     */
    public function useFreeText(): void
    {
        $this->assign(['recipe_id' => null, 'custom_text' => $this->validatedSearch()]);
        $this->finishChange();
    }

    /**
     * Move this meal to another slot of the week, swapping both when it is taken.
     */
    public function moveTo(string $date, string $mealType): void
    {
        $item = $this->menuItem();

        if (! $item || ! collect($this->moveTargets())->contains(fn (array $target) => $target['date'] === $date && $target['meal_type'] === $mealType)) {
            return;
        }

        $target = $this->menuItem($date, $mealType);

        if ($target) {
            $contents = ['recipe_id', 'custom_text', 'shopping_list_added_at'];
            [$itemContents, $targetContents] = [$item->only($contents), $target->only($contents)];

            DB::transaction(function () use ($item, $target, $itemContents, $targetContents) {
                $item->fill($targetContents)->saveQuietly();
                $target->fill($itemContents)->saveQuietly();
            });
        } else {
            $item->update(['date' => $date, 'meal_type' => $mealType]);
        }

        $this->finishChange();
    }

    /**
     * Slots of the same week this meal can be moved to.
     *
     * @return array<int, array{date: string, meal_type: string, label: string, current: ?string}>
     */
    public function moveTargets(): array
    {
        $start = Carbon::parse($this->date)->startOfWeek(Carbon::MONDAY);
        $mealTypes = array_filter(
            MealType::cases(),
            fn (MealType $mealType) => $mealType->recipeType() === $this->mealTypeEnum->recipeType(),
        );
        $planned = MenuItem::with('recipe')
            ->where('household_id', $this->householdId())
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $start->copy()->addDays(6))
            ->get()
            ->keyBy(fn (MenuItem $item) => $item->date->format('Y-m-d').'_'.$item->meal_type->value);

        $targets = [];

        foreach (range(0, 6) as $offset) {
            $date = $start->copy()->addDays($offset);

            foreach ($mealTypes as $mealType) {
                if ($date->format('Y-m-d') === $this->date && $mealType === $this->mealTypeEnum) {
                    continue;
                }

                $targets[] = [
                    'date' => $date->format('Y-m-d'),
                    'meal_type' => $mealType->value,
                    'label' => Str::ucfirst($date->translatedFormat('l')).', '.Str::lower($mealType->label()),
                    'current' => $planned->get($date->format('Y-m-d').'_'.$mealType->value)?->label(),
                ];
            }
        }

        return $targets;
    }

    private function menuItem(?string $date = null, ?string $mealType = null): ?MenuItem
    {
        return MenuItem::where('household_id', $this->householdId())
            ->whereDate('date', $date ?? $this->date)
            ->where('meal_type', $mealType ?? $this->mealType)
            ->first();
    }

    /**
     * @param  array{recipe_id: ?int, custom_text: ?string}  $contents
     */
    private function assign(array $contents): void
    {
        $item = $this->menuItem() ?? new MenuItem([
            'household_id' => $this->householdId(),
            'user_id' => auth()->id(),
            'date' => $this->date,
            'meal_type' => $this->mealType,
        ]);

        $item->fill($contents)->save();
    }

    private function validatedSearch(): string
    {
        $this->searchQuery = trim($this->searchQuery);

        $this->validate(
            ['searchQuery' => 'required|string|max:255'],
            ['searchQuery.required' => 'Escriu un nom.', 'searchQuery.max' => 'El nom és massa llarg.'],
        );

        return $this->searchQuery;
    }

    private function finishChange(): void
    {
        $this->refreshFromMenu();
        $this->dispatch('menu-updated');
    }

    public function getCurrentRecipe(): ?Recipe
    {
        if (! $this->selectedRecipeId) {
            return null;
        }

        return Recipe::where('household_id', $this->householdId())->with('ingredientItems')->find($this->selectedRecipeId);
    }

    /**
     * Favourite recipes and those not planned for a while, shown before searching.
     *
     * @return Collection<int, Recipe>
     */
    private function suggestedRecipes(): Collection
    {
        if (! $this->showSelector || trim($this->searchQuery) !== '') {
            return collect();
        }

        $recentlyPlanned = MenuItem::where('household_id', $this->householdId())
            ->whereNotNull('recipe_id')
            ->whereDate('date', '>=', Carbon::parse($this->date)->subDays(7))
            ->whereDate('date', '<=', Carbon::parse($this->date)->addDays(7))
            ->pluck('recipe_id');

        return Recipe::where('household_id', $this->householdId())
            ->where('type', $this->mealTypeEnum->recipeType())
            ->whereNotIn('id', $recentlyPlanned)
            ->withMax('menuItems', 'date')
            ->orderByDesc('is_favorite')
            ->orderBy('menu_items_max_date')
            ->limit(4)
            ->get();
    }

    public function render()
    {
        $recipesQuery = Recipe::where('household_id', $this->householdId())
            ->where('type', $this->mealTypeEnum->recipeType());

        if (trim($this->searchQuery) !== '') {
            $recipesQuery->where('name', 'like', '%'.$this->searchQuery.'%');
        }

        return view('livewire.meal-slot', [
            'currentRecipe' => $this->getCurrentRecipe(),
            'moveTargets' => $this->showSelector && ($this->selectedRecipeId || $this->customText) ? $this->moveTargets() : [],
            'suggestedRecipes' => $this->suggestedRecipes(),
            'recipes' => $recipesQuery->orderBy('name')->get(),
        ]);
    }
}
