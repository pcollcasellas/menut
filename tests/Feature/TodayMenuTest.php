<?php

namespace Tests\Feature;

use App\Livewire\TodayMenu;
use App\Models\MenuItem;
use App\Models\Recipe;
use App\Models\SchoolMenuDay;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TodayMenuTest extends TestCase
{
    use RefreshDatabase;

    public function test_requires_authentication(): void
    {
        $this->get('/today')->assertRedirect('/login');
    }

    public function test_shows_today_and_tomorrow_with_the_school_menu(): void
    {
        $user = User::factory()->create();
        $recipe = Recipe::factory()->create(['user_id' => $user->id, 'name' => 'Arròs de verdures', 'instructions' => 'Bullir l\'arròs']);
        $this->plan($user, 0, ['recipe_id' => $recipe->id]);
        $this->plan($user, 1, ['custom_text' => 'Sopem fora']);
        $this->plan($user, 2, ['custom_text' => 'Demà passat']);
        SchoolMenuDay::factory()->create(['household_id' => $user->household_id, 'dishes' => ['Rap al forn']]);

        Livewire::actingAs($user)->test(TodayMenu::class)
            ->assertSeeInOrder(['Avui', 'Arròs de verdures', 'Bullir', 'Rap al forn', 'Demà', 'Sopem fora'])
            ->assertDontSee('Demà passat')
            ->assertDontSee('Esmorzar');
    }

    public function test_shows_breakfast_when_enabled(): void
    {
        Livewire::actingAs(User::factory()->withBreakfast()->create())->test(TodayMenu::class)->assertSee('Esmorzar');
    }

    public function test_does_not_show_other_households(): void
    {
        $this->plan(User::factory()->create(), 0, ['custom_text' => 'Plat aliè']);

        Livewire::actingAs(User::factory()->create())->test(TodayMenu::class)
            ->assertDontSee('Plat aliè')
            ->assertSee('Encara no hi ha res');
    }

    public function test_bottom_navigation_marks_the_current_page(): void
    {
        $this->actingAs(User::factory()->create())->get('/today')
            ->assertOk()
            ->assertSee('Navegació principal')
            ->assertSee('aria-current="page"', false);
    }

    /**
     * @param  array<string, mixed>  $contents
     */
    private function plan(User $user, int $daysFromToday, array $contents): void
    {
        MenuItem::create([
            'household_id' => $user->household_id,
            'user_id' => $user->id,
            'date' => today()->addDays($daysFromToday)->format('Y-m-d'),
            'meal_type' => 'dinner',
            ...$contents,
        ]);
    }
}
