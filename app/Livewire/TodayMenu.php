<?php

namespace App\Livewire;

use App\Enums\MealType;
use App\Livewire\Concerns\BelongsToHousehold;
use App\Models\MenuItem;
use App\Models\SchoolMenuDay;
use Carbon\CarbonImmutable;
use Livewire\Component;

class TodayMenu extends Component
{
    use BelongsToHousehold;

    public function render()
    {
        $today = CarbonImmutable::today();

        return view('livewire.today-menu', [
            'days' => collect(['Avui' => $today, 'Demà' => $today->addDay()])
                ->map(fn (CarbonImmutable $date) => [
                    'date' => $date,
                    'school' => SchoolMenuDay::where('household_id', $this->householdId())->whereDate('date', $date)->first(),
                    'meals' => $this->mealsFor($date),
                ]),
        ]);
    }

    /**
     * @return array<int, array{type: MealType, item: ?MenuItem}>
     */
    private function mealsFor(CarbonImmutable $date): array
    {
        $items = MenuItem::with('recipe.ingredientItems')
            ->where('household_id', $this->householdId())
            ->whereDate('date', $date)
            ->get()
            ->keyBy(fn (MenuItem $item) => $item->meal_type->value);

        return collect(MealType::cases())
            ->reject(fn (MealType $type) => $type->isBreakfast() && ! auth()->user()->show_breakfast)
            ->map(fn (MealType $type) => ['type' => $type, 'item' => $items->get($type->value)])
            ->values()
            ->all();
    }
}
