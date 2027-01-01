<?php

namespace App\Livewire;

use App\Enums\GrocerySection;
use App\Enums\MealType;
use App\Livewire\Concerns\BelongsToHousehold;
use App\Models\Ingredient;
use App\Models\MenuItem;
use App\Models\ShoppingListItem;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Component;

class ShoppingList extends Component
{
    use BelongsToHousehold;

    public string $newItemName = '';

    public bool $showAddFromRecipes = false;

    public string $startDate = '';

    public string $startMealType = 'lunch';

    public string $endDate = '';

    public string $endMealType = 'dinner';

    public bool $includeAlreadyAdded = false;

    public ?string $addedMessage = null;

    public function mount(): void
    {
        // Default date range: current week (Monday to Sunday)
        $this->startDate = Carbon::now()->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
        $this->endDate = Carbon::now()->endOfWeek(Carbon::SUNDAY)->format('Y-m-d');
    }

    #[Computed]
    public function toBuyItems()
    {
        return ShoppingListItem::where('household_id', $this->householdId())
            ->where('is_bought', false)
            ->orderBy('name')
            ->get();
    }

    /**
     * Items to buy grouped by supermarket section, in the order of the sections.
     *
     * @return Collection<string, Collection<int, ShoppingListItem>>
     */
    #[Computed]
    public function itemsBySection(): Collection
    {
        $chosenSections = Ingredient::where('household_id', $this->householdId())
            ->whereNotNull('section')
            ->get()
            ->mapWithKeys(fn (Ingredient $ingredient) => [Str::lower($ingredient->name) => $ingredient->section]);

        $grouped = $this->toBuyItems->groupBy(
            fn (ShoppingListItem $item) => ($chosenSections->get(Str::lower($item->name)) ?? GrocerySection::guess($item->name))->value,
        );

        return collect(GrocerySection::cases())
            ->mapWithKeys(fn (GrocerySection $section) => [$section->value => $grouped->get($section->value)])
            ->filter();
    }

    /**
     * Move a product to another section and remember it for the next times.
     */
    public function changeSection(int $itemId, string $section): void
    {
        $item = ShoppingListItem::where('household_id', $this->householdId())->findOrFail($itemId);
        $newSection = GrocerySection::tryFrom($section);

        if (! $newSection) {
            return;
        }

        Ingredient::findOrCreateForHousehold($this->householdId(), $item->name)->update(['section' => $newSection]);
    }

    #[Computed]
    public function boughtItems()
    {
        return ShoppingListItem::where('household_id', $this->householdId())
            ->where('is_bought', true)
            ->orderBy('updated_at', 'desc')
            ->get();
    }

    public function addItem(): void
    {
        $name = trim($this->newItemName);

        if ($name === '') {
            return;
        }

        // Check if item already exists (case-insensitive) and is not bought
        $existing = ShoppingListItem::where('household_id', $this->householdId())
            ->whereRaw('LOWER(name) = ?', [strtolower($name)])
            ->where('is_bought', false)
            ->first();

        if ($existing) {
            // Increment quantity if exists
            $existing->increment('quantity');
        } else {
            ShoppingListItem::create([
                'household_id' => $this->householdId(),
                'user_id' => auth()->id(),
                'name' => $name,
                'quantity' => 1,
                'is_bought' => false,
            ]);
        }

        $this->newItemName = '';
    }

    public function incrementQuantity(int $itemId): void
    {
        $item = ShoppingListItem::where('household_id', $this->householdId())
            ->findOrFail($itemId);

        $item->increment('quantity');
    }

    public function decrementQuantity(int $itemId): void
    {
        $item = ShoppingListItem::where('household_id', $this->householdId())
            ->findOrFail($itemId);

        if ($item->quantity <= 1) {
            $item->delete();
        } else {
            $item->decrement('quantity');
        }
    }

    public function toggleBought(int $itemId): void
    {
        $item = ShoppingListItem::where('household_id', $this->householdId())
            ->findOrFail($itemId);

        $item->update(['is_bought' => ! $item->is_bought]);
    }

    public function deleteItem(int $itemId): void
    {
        ShoppingListItem::where('household_id', $this->householdId())
            ->findOrFail($itemId)
            ->delete();
    }

    public function clearAllBought(): void
    {
        ShoppingListItem::where('household_id', $this->householdId())
            ->where('is_bought', true)
            ->delete();
    }

    public function clearAll(): void
    {
        ShoppingListItem::where('household_id', $this->householdId())
            ->delete();

        MenuItem::where('household_id', $this->householdId())
            ->whereNotNull('shopping_list_added_at')
            ->update(['shopping_list_added_at' => null]);
    }

    public function toggleAddFromRecipes(): void
    {
        $this->showAddFromRecipes = ! $this->showAddFromRecipes;
        $this->addedMessage = null;
    }

    public function addFromRecipes(): void
    {
        // Parse dates from Y-m-d format (native date input format)
        $startDateObj = Carbon::parse($this->startDate)->startOfDay();
        $endDateObj = Carbon::parse($this->endDate)->endOfDay();

        // Get all menu items in the date range
        $menuItems = MenuItem::with('recipe.ingredientItems')
            ->where('household_id', $this->householdId())
            ->whereDate('date', '>=', $startDateObj)
            ->whereDate('date', '<=', $endDateObj)
            ->when(! $this->includeAlreadyAdded, fn ($query) => $query->whereNull('shopping_list_added_at'))
            ->get();

        // Filter by meal type bounds
        $menuItems = $menuItems->filter(function ($item) use ($startDateObj, $endDateObj) {
            // If same date as start, check meal type
            if ($item->date->isSameDay($startDateObj)) {
                if ($this->startMealType === 'dinner' && $item->meal_type === MealType::Lunch) {
                    return false;
                }
            }

            // If same date as end, check meal type
            if ($item->date->isSameDay($endDateObj)) {
                if ($this->endMealType === 'lunch' && $item->meal_type === MealType::Dinner) {
                    return false;
                }
            }

            return true;
        });

        // Count ingredients across all recipes (case-insensitive)
        $ingredientCounts = [];
        foreach ($menuItems as $menuItem) {
            if ($menuItem->recipe && $menuItem->recipe->ingredientItems) {
                foreach ($menuItem->recipe->ingredientItems as $ingredient) {
                    $key = strtolower($ingredient->name);
                    if (! isset($ingredientCounts[$key])) {
                        $ingredientCounts[$key] = [
                            'name' => $ingredient->name,
                            'count' => 0,
                        ];
                    }
                    $ingredientCounts[$key]['count']++;
                }
            }
        }

        // Add or update each ingredient with quantity
        foreach ($ingredientCounts as $data) {
            $existing = ShoppingListItem::where('household_id', $this->householdId())
                ->whereRaw('LOWER(name) = ?', [strtolower($data['name'])])
                ->where('is_bought', false)
                ->first();

            if ($existing) {
                $existing->increment('quantity', $data['count']);
            } else {
                ShoppingListItem::create([
                    'household_id' => $this->householdId(),
                    'user_id' => auth()->id(),
                    'name' => $data['name'],
                    'quantity' => $data['count'],
                    'is_bought' => false,
                ]);
            }
        }

        $addedMenuItemIds = $menuItems
            ->filter(fn (MenuItem $menuItem) => $menuItem->recipe?->ingredientItems->isNotEmpty())
            ->pluck('id');

        MenuItem::whereKey($addedMenuItemIds)->update(['shopping_list_added_at' => now()]);

        $this->addedMessage = $ingredientCounts === []
            ? 'No hi ha ingredients nous per afegir en aquestes dates.'
            : 'Ingredients afegits: '.count($ingredientCounts).'.';
        $this->includeAlreadyAdded = false;
        $this->showAddFromRecipes = false;
    }

    public function render()
    {
        return view('livewire.shopping-list');
    }
}
