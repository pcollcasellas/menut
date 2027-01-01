<?php

namespace Database\Factories;

use App\Models\Household;
use App\Models\SchoolMenuDay;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SchoolMenuDay>
 */
class SchoolMenuDayFactory extends Factory
{
    protected $model = SchoolMenuDay::class;

    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'date' => now()->format('Y-m-d'),
            'dishes' => ['Crema de carbassa', 'Pollastre al forn', 'Fruita de temporada'],
            'snack' => 'Pa amb oli',
            'is_closed' => false,
            'note' => null,
        ];
    }

    public function closed(string $note = 'Festiu'): static
    {
        return $this->state(fn (array $attributes) => [
            'dishes' => [],
            'snack' => null,
            'is_closed' => true,
            'note' => $note,
        ]);
    }
}
