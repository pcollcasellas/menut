<?php

namespace Tests\Feature;

use App\Enums\RecipeType;
use App\Livewire\MealSlot;
use App\Models\MenuItem;
use App\Models\Recipe;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MealSlotQuickActionsTest extends TestCase
{
    use RefreshDatabase;

    private const MONDAY = '2027-01-04';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    public function test_can_create_a_recipe_from_the_slot(): void
    {
        $this->slot()
            ->call('toggleSelector')
            ->set('searchQuery', ' Crema de porro ')
            ->assertSee('Crear la recepta «Crema de porro»')
            ->call('createRecipe')
            ->assertSet('showSelector', false)
            ->assertDispatched('menu-updated')
            ->assertSee('Crema de porro');

        $recipe = Recipe::sole();
        $this->assertSame('Crema de porro', $recipe->name);
        $this->assertSame($this->user->household_id, $recipe->household_id);
        $this->assertSame($recipe->id, MenuItem::sole()->recipe_id);
    }

    public function test_breakfast_slot_creates_breakfast_recipes(): void
    {
        $this->slot('breakfast')->set('searchQuery', 'Torrades')->call('createRecipe');

        $this->assertSame(RecipeType::Breakfast, Recipe::sole()->type);
    }

    public function test_creating_reuses_a_recipe_with_the_same_name(): void
    {
        $recipe = $this->recipe('Ànec amb peres');

        $this->slot()->set('searchQuery', 'ànec amb peres')->call('createRecipe');

        $this->assertSame($recipe->id, MenuItem::sole()->recipe_id);
        $this->assertSame(1, Recipe::count());
    }

    public function test_can_plan_free_text_without_a_recipe(): void
    {
        $this->plan(self::MONDAY, 'lunch', ['recipe_id' => $this->recipe('Arròs')->id]);

        $this->slot()->set('searchQuery', 'Sopem fora')->call('useFreeText')->assertSee('Sopem fora')->assertDontSee('Arròs');

        $item = MenuItem::sole();
        $this->assertNull($item->recipe_id);
        $this->assertSame('Sopem fora', $item->label());
    }

    public function test_selecting_a_recipe_replaces_the_free_text(): void
    {
        $this->plan(self::MONDAY, 'lunch', ['custom_text' => 'Sobres']);
        $recipe = $this->recipe('Arròs');

        $this->slot()->assertSee('Sobres')->call('selectRecipe', $recipe->id)->assertSee('Arròs')->assertDontSee('Sobres');

        $this->assertNull(MenuItem::sole()->custom_text);
    }

    #[DataProvider('invalidNames')]
    public function test_rejects_invalid_names(string $name): void
    {
        $this->slot()->set('searchQuery', $name)->call('createRecipe')->assertHasErrors('searchQuery');
        $this->slot()->set('searchQuery', $name)->call('useFreeText')->assertHasErrors('searchQuery');

        $this->assertSame(0, Recipe::count());
        $this->assertSame(0, MenuItem::count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidNames(): array
    {
        return ['empty' => ['   '], 'too long' => [str_repeat('a', 256)]];
    }

    public function test_cannot_select_a_recipe_from_another_household(): void
    {
        $this->expectException(ModelNotFoundException::class);

        $this->slot()->call('selectRecipe', Recipe::factory()->create()->id);
    }

    public function test_can_move_a_meal_to_an_empty_slot(): void
    {
        $item = $this->plan(self::MONDAY, 'lunch', ['recipe_id' => $this->recipe('Arròs')->id, 'shopping_list_added_at' => now()]);

        $this->slot()->call('moveTo', '2027-01-07', 'dinner')->assertDontSee('Arròs')->assertDispatched('menu-updated');

        $item->refresh();
        $this->assertSame('2027-01-07', $item->date->format('Y-m-d'));
        $this->assertSame('dinner', $item->meal_type->value);
        $this->assertNotNull($item->shopping_list_added_at);
    }

    public function test_moving_to_a_taken_slot_swaps_both_meals(): void
    {
        $rice = $this->recipe('Arròs');
        $monday = $this->plan(self::MONDAY, 'lunch', ['recipe_id' => $rice->id, 'shopping_list_added_at' => now()]);
        $tuesday = $this->plan('2027-01-05', 'dinner', ['custom_text' => 'Pizza']);

        $this->slot()->call('toggleSelector')->assertSee('Intercanviar amb Pizza')->call('moveTo', '2027-01-05', 'dinner')->assertSee('Pizza');

        $this->assertSame('Pizza', $monday->refresh()->label());
        $this->assertNull($monday->shopping_list_added_at);
        $this->assertSame($rice->id, $tuesday->refresh()->recipe_id);
        $this->assertNull($tuesday->custom_text);
        $this->assertNotNull($tuesday->shopping_list_added_at);
    }

    #[DataProvider('invalidTargets')]
    public function test_ignores_invalid_move_targets(string $date, string $mealType): void
    {
        $item = $this->plan(self::MONDAY, 'lunch', ['custom_text' => 'Pizza']);

        $this->slot()->call('moveTo', $date, $mealType);

        $this->assertSame(self::MONDAY, $item->refresh()->date->format('Y-m-d'));
        $this->assertSame('lunch', $item->meal_type->value);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidTargets(): array
    {
        return [
            'another week' => ['2027-01-11', 'lunch'],
            'breakfast' => ['2027-01-05', 'breakfast'],
            'unknown meal' => ['2027-01-05', 'snack'],
            'not a date' => ['demà', 'lunch'],
        ];
    }

    public function test_deleting_a_recipe_still_removes_it_from_the_menu(): void
    {
        $recipe = $this->recipe('Arròs');
        $this->plan(self::MONDAY, 'lunch', ['recipe_id' => $recipe->id]);

        $recipe->delete();

        $this->assertSame(0, MenuItem::count());
    }

    private function slot(string $mealType = 'lunch'): Testable
    {
        return Livewire::test(MealSlot::class, ['date' => self::MONDAY, 'mealType' => $mealType]);
    }

    private function recipe(string $name): Recipe
    {
        return Recipe::factory()->create(['user_id' => $this->user->id, 'name' => $name]);
    }

    /**
     * @param  array<string, mixed>  $contents
     */
    private function plan(string $date, string $mealType, array $contents): MenuItem
    {
        return MenuItem::create([
            'household_id' => $this->user->household_id,
            'user_id' => $this->user->id,
            'date' => $date,
            'meal_type' => $mealType,
            ...$contents,
        ]);
    }
}
