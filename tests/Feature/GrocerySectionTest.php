<?php

namespace Tests\Feature;

use App\Enums\GrocerySection;
use App\Livewire\ShoppingList;
use App\Models\Ingredient;
use App\Models\ShoppingListItem;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GrocerySectionTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('products')]
    public function test_guesses_the_section(string $name, GrocerySection $expected): void
    {
        $this->assertSame($expected, GrocerySection::guess($name));
    }

    /**
     * @return array<int, array{string, GrocerySection}>
     */
    public static function products(): array
    {
        return [
            ['Pastanaga', GrocerySection::Produce],
            ['Pasta', GrocerySection::Pantry],
            ['Tomàquets', GrocerySection::Produce],
            ['Tomàquet fregit', GrocerySection::Pantry],
            ['Carbassó', GrocerySection::Produce],
            ['Pebrot vermell', GrocerySection::Produce],
            ['Pebre', GrocerySection::Pantry],
            ['Alls', GrocerySection::Produce],
            ['Mongeta verda', GrocerySection::Produce],
            ['Mongetes', GrocerySection::Pantry],
            ['Pollastre', GrocerySection::Meat],
            ['Brou de pollastre', GrocerySection::Pantry],
            ['Salmó', GrocerySection::Fish],
            ['Ous', GrocerySection::Dairy],
            ['Llet', GrocerySection::Dairy],
            ['Pa de pagès', GrocerySection::Bakery],
            ['Pa ratllat', GrocerySection::Pantry],
            ['Paper de cuina', GrocerySection::Household],
            ['Pèsols congelats', GrocerySection::Frozen],
            ['Vi blanc', GrocerySection::Drinks],
            ['Piles', GrocerySection::Other],
            ['', GrocerySection::Other],
        ];
    }

    public function test_items_are_grouped_in_section_order(): void
    {
        $user = User::factory()->create();
        $this->item($user, 'Arròs');
        $this->item($user, 'Ceba');
        $this->item($user, 'Api');

        $component = Livewire::actingAs($user)->test(ShoppingList::class)->assertSeeInOrder(['Fruita i verdura', 'Api', 'Ceba', 'Rebost', 'Arròs']);

        $this->assertSame(['produce', 'pantry'], $component->instance()->itemsBySection->keys()->all());
    }

    public function test_changing_the_section_is_remembered_for_the_household(): void
    {
        $user = User::factory()->create();
        $item = $this->item($user, 'Piles');

        Livewire::actingAs($user)->test(ShoppingList::class)
            ->call('changeSection', $item->id, 'household')
            ->call('clearAll')
            ->set('newItemName', 'piles')
            ->call('addItem')
            ->assertSee('Casa i higiene');

        $this->assertSame(GrocerySection::Household, Ingredient::sole()->section);

        $other = User::factory()->create();
        $this->item($other, 'Piles');
        Livewire::actingAs($other)->test(ShoppingList::class)->assertSeeHtml('>Altres</h3>');
    }

    public function test_ignores_unknown_sections(): void
    {
        $user = User::factory()->create();
        $item = $this->item($user, 'Piles');

        Livewire::actingAs($user)->test(ShoppingList::class)->call('changeSection', $item->id, 'inventada');

        $this->assertSame(0, Ingredient::count());
    }

    public function test_cannot_change_the_section_of_another_household(): void
    {
        $item = $this->item(User::factory()->create(), 'Piles');

        $this->expectException(ModelNotFoundException::class);

        Livewire::actingAs(User::factory()->create())->test(ShoppingList::class)->call('changeSection', $item->id, 'pantry');
    }

    public function test_list_refreshes_periodically(): void
    {
        Livewire::actingAs(User::factory()->create())->test(ShoppingList::class)->assertSeeHtml('wire:poll.10s.visible');
    }

    private function item(User $user, string $name): ShoppingListItem
    {
        return ShoppingListItem::create(['household_id' => $user->household_id, 'user_id' => $user->id, 'name' => $name, 'quantity' => 1]);
    }
}
