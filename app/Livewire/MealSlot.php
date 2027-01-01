<?php

namespace App\Livewire;

use App\Enums\MealType;
use App\Livewire\Concerns\BelongsToHousehold;
use App\Models\MenuItem;
use App\Models\Recipe;
use Carbon\Carbon;
use Illuminate\Support\Collection;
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
        $menuItem = MenuItem::where('household_id', $this->householdId())
            ->whereDate('date', $this->date)
            ->where('meal_type', $this->mealType)
            ->first();

        $this->selectedRecipeId = $menuItem?->recipe_id;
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
            MenuItem::where('household_id', $this->householdId())
                ->whereDate('date', $this->date)
                ->where('meal_type', $this->mealType)
                ->delete();
            $this->selectedRecipeId = null;
        } else {
            $existing = MenuItem::where('household_id', $this->householdId())
                ->whereDate('date', $this->date)
                ->where('meal_type', $this->mealType)
                ->first();

            if ($existing) {
                $existing->update(['recipe_id' => $recipeId]);
            } else {
                MenuItem::create([
                    'household_id' => $this->householdId(),
                    'user_id' => auth()->id(),
                    'date' => $this->date,
                    'meal_type' => $this->mealType,
                    'recipe_id' => $recipeId,
                ]);
            }
            $this->selectedRecipeId = $recipeId;
        }

        $this->showSelector = false;
        $this->searchQuery = '';
        $this->dispatch('menu-updated');
    }

    public function getCurrentRecipe(): ?Recipe
    {
        if (! $this->selectedRecipeId) {
            return null;
        }

        return Recipe::with('ingredientItems')->find($this->selectedRecipeId);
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
            'suggestedRecipes' => $this->suggestedRecipes(),
            'recipes' => $recipesQuery->orderBy('name')->get(),
        ]);
    }
}
