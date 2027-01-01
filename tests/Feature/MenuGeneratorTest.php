<?php

namespace Tests\Feature;

use App\Enums\AiRequestStatus;
use App\Enums\AiRequestType;
use App\Enums\MealType;
use App\Jobs\GenerateWeeklyMenu;
use App\Livewire\MealSlot;
use App\Livewire\MenuGenerator;
use App\Livewire\RecipeManager;
use App\Livewire\WeeklyMenu;
use App\Models\AiRequest;
use App\Models\MenuItem;
use App\Models\Recipe;
use App\Models\SchoolMenuDay;
use App\Models\User;
use App\Services\Ai\AiException;
use App\Services\Ai\ClaudeClient;
use App\Services\Ai\MenuPlanner;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class MenuGeneratorTest extends TestCase
{
    use RefreshDatabase;

    private const WEEK = '2027-01-04';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.anthropic.key' => 'test-key']);
        Carbon::setTestNow('2027-01-06 09:00');

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    public function test_empty_slots_skip_past_days_and_planned_meals(): void
    {
        $this->planMeal('2027-01-06', 'lunch', $this->recipe('Arròs'));

        $slots = MenuPlanner::emptySlots($this->user->household_id, self::WEEK, [MealType::Lunch, MealType::Dinner]);

        $this->assertCount(9, $slots);
        $this->assertSame('2027-01-06_dinner', $slots[0]);
        $this->assertSame('2027-01-10_dinner', $slots[8]);
    }

    public function test_planner_sends_the_context_and_normalizes_the_response(): void
    {
        $fish = $this->recipe('Salmó al forn');
        $fish->update(['is_favorite' => true]);
        $omelette = $this->recipe('Truita');
        $breakfast = Recipe::factory()->breakfast()->create(['user_id' => $this->user->id, 'name' => 'Torrades']);
        $foreign = Recipe::factory()->create(['name' => 'Recepta aliena']);
        $this->planMeal('2026-12-30', 'dinner', $omelette);
        SchoolMenuDay::factory()->create(['household_id' => $this->user->household_id, 'date' => '2027-01-07', 'dishes' => ['Llenties guisades']]);

        $prompt = '';
        $this->mock(ClaudeClient::class, function (MockInterface $mock) use (&$prompt, $fish, $breakfast, $foreign) {
            $mock->shouldReceive('structured')->once()->andReturnUsing(function (string $system, array $content) use (&$prompt, $fish, $breakfast, $foreign) {
                $prompt = $content[0]['text'];

                return ['meals' => [
                    $this->meal('2027-01-08_dinner', null, 'TRUITA'),
                    $this->meal('2027-01-07_dinner', $fish->id, 'un altre nom'),
                    $this->meal('2027-01-07_lunch', $breakfast->id, 'Torrades'),
                    $this->meal('2027-01-08_lunch', $foreign->id, 'Crema de porro', ['porro', 'Porro', 'patata']),
                    $this->meal('2027-01-20_lunch', null, 'Fora de la setmana'),
                ]];
            });
        });

        $meals = app(MenuPlanner::class)->plan(
            $this->user->household_id,
            self::WEEK,
            ['2027-01-07_lunch', '2027-01-07_dinner', '2027-01-08_lunch', '2027-01-08_dinner'],
            'més peix',
        );

        $this->assertStringContainsString('Llenties guisades', $prompt);
        $this->assertStringContainsString('2026-12-30 (dimecres) Sopar: Truita', $prompt);
        $this->assertStringContainsString('[preferida] Salmó al forn', $prompt);
        $this->assertStringContainsString('més peix', $prompt);
        $this->assertStringNotContainsString('Recepta aliena', $prompt);
        $this->assertStringNotContainsString($this->user->name, $prompt);

        $this->assertSame(['2027-01-07_dinner', '2027-01-08_lunch', '2027-01-08_dinner'], array_column($meals, 'slot'));
        $this->assertSame([$fish->id, null, $omelette->id], array_column($meals, 'recipe_id'));
        $this->assertSame('Salmó al forn', $meals[0]['name']);
        $this->assertSame(['Porro', 'Patata'], $meals[1]['ingredients']);
    }

    public function test_planner_fails_without_valid_meals(): void
    {
        $this->mock(ClaudeClient::class, fn (MockInterface $mock) => $mock->shouldReceive('structured')->andReturn(['meals' => []]));

        $this->expectException(AiException::class);

        app(MenuPlanner::class)->plan($this->user->household_id, self::WEEK, ['2027-01-07_lunch']);
    }

    public function test_weekly_menu_opens_the_generator(): void
    {
        Livewire::test(WeeklyMenu::class)
            ->assertSee('Generar menú')
            ->call('openGenerator')
            ->assertDispatched('open-menu-generator', weekStart: self::WEEK);

        $this->get('/dashboard')->assertOk()->assertSeeLivewire(MenuGenerator::class);
    }

    public function test_generating_queues_a_request_for_the_empty_slots(): void
    {
        Queue::fake();

        $this->openGenerator()
            ->set('notes', 'Dijous no hi som')
            ->call('generate')
            ->assertSee('Pensant el menú')
            ->call('generate');

        $aiRequest = AiRequest::sole();
        $this->assertSame(AiRequestType::WeeklyMenu, $aiRequest->type);
        $this->assertSame('Dijous no hi som', $aiRequest->payload['notes']);
        $this->assertCount(10, $aiRequest->payload['slots']);
        Queue::assertPushed(GenerateWeeklyMenu::class, 1);
    }

    public function test_generating_requires_an_api_key(): void
    {
        Queue::fake();
        config(['services.anthropic.key' => null]);

        $this->openGenerator()->call('generate')->assertSee('Falta configurar la clau');

        Queue::assertNothingPushed();
    }

    public function test_past_weeks_cannot_be_generated(): void
    {
        Queue::fake();

        Livewire::test(MenuGenerator::class)
            ->call('open', '2026-12-28')
            ->assertSee('No queda cap àpat buit')
            ->call('generate');

        Queue::assertNothingPushed();
    }

    public function test_job_failure_is_shown_to_the_user(): void
    {
        $this->mock(ClaudeClient::class, fn (MockInterface $mock) => $mock->shouldReceive('structured')->andThrow(new AiException('Sense saldo.')));

        $this->openGenerator()
            ->call('generate')
            ->call('checkRequest')
            ->assertSet('aiRequestId', null)
            ->assertSee('Sense saldo.');

        $this->assertSame(AiRequestStatus::Failed, AiRequest::sole()->status);
    }

    public function test_applying_respects_choices_and_creates_new_recipes_once(): void
    {
        $fish = $this->recipe('Salmó al forn');
        $omelette = $this->recipe('Truita');
        $foreign = Recipe::factory()->create();

        $this->openGeneratorWith([
            $this->meal('2027-01-07_lunch', $fish->id, 'Salmó al forn'),
            $this->meal('2027-01-07_dinner', $fish->id, 'Salmó al forn'),
            $this->meal('2027-01-08_lunch', null, 'Crema de porro', ['Porro']),
            $this->meal('2027-01-08_dinner', $fish->id, 'Salmó al forn'),
            $this->meal('2027-01-09_lunch', null, 'Crema de porro', ['Porro']),
            $this->meal('2027-01-09_dinner', $fish->id, 'Salmó al forn'),
        ])
            ->set('choices.2027-01-07_dinner', (string) $omelette->id)
            ->set('choices.2027-01-08_dinner', '')
            ->set('choices.2027-01-09_dinner', (string) $foreign->id)
            ->call('apply')
            ->assertSet('showModal', false)
            ->assertDispatched('menu-updated');

        $new = Recipe::where('household_id', $this->user->household_id)->where('name', 'Crema de porro')->sole();
        $this->assertSame(['Porro'], $new->ingredientItems->pluck('name')->all());
        $this->assertSame([
            '2027-01-07_lunch' => $fish->id,
            '2027-01-07_dinner' => $omelette->id,
            '2027-01-08_lunch' => $new->id,
            '2027-01-09_lunch' => $new->id,
        ], MenuItem::orderBy('id')->get()->mapWithKeys(fn (MenuItem $item) => [
            $item->date->format('Y-m-d').'_'.$item->meal_type->value => $item->recipe_id,
        ])->all());
        $this->assertNotNull(AiRequest::sole()->consumed_at);
    }

    public function test_applying_never_overwrites_a_meal_planned_meanwhile(): void
    {
        $fish = $this->recipe('Salmó al forn');
        $omelette = $this->recipe('Truita');
        $component = $this->openGeneratorWith([$this->meal('2027-01-07_lunch', $fish->id, 'Salmó al forn')]);

        $this->planMeal('2027-01-07', 'lunch', $omelette);
        $component->call('apply');

        $this->assertSame($omelette->id, MenuItem::sole()->recipe_id);
    }

    public function test_discarding_does_not_create_anything(): void
    {
        $this->openGeneratorWith([$this->meal('2027-01-08_lunch', null, 'Crema de porro')])
            ->call('discard')
            ->assertSet('suggestions', []);

        $this->assertSame(0, MenuItem::count());
        $this->assertSame(0, Recipe::count());
    }

    public function test_proposals_of_other_households_are_not_shown(): void
    {
        AiRequest::factory()->completed(['meals' => [$this->meal('2027-01-08_lunch', null, 'Plat aliè')]])
            ->create(['type' => AiRequestType::WeeklyMenu, 'payload' => ['week_start' => self::WEEK]]);

        $this->openGenerator()->assertSet('suggestions', [])->assertDontSee('Plat aliè');
    }

    public function test_regenerating_sends_the_rejected_dishes(): void
    {
        Queue::fake();

        $this->openGeneratorWith([$this->meal('2027-01-08_lunch', null, 'Crema de porro')])->call('generate');

        $this->assertSame(['Crema de porro'], AiRequest::latest('id')->first()->payload['rejected']);
    }

    public function test_recipes_can_be_marked_as_favorite(): void
    {
        $recipe = $this->recipe('Truita');

        Livewire::test(RecipeManager::class)->call('toggleFavorite', $recipe->id);
        $this->assertTrue($recipe->refresh()->is_favorite);

        $this->expectException(ModelNotFoundException::class);
        Livewire::test(RecipeManager::class)->call('toggleFavorite', Recipe::factory()->create()->id);
    }

    public function test_slot_suggests_favorites_and_recipes_not_planned_recently(): void
    {
        $recent = $this->recipe('Recent');
        $old = $this->recipe('Antiga');
        $never = $this->recipe('Mai feta');
        $favorite = $this->recipe('Preferida');
        $favorite->update(['is_favorite' => true]);
        $this->planMeal('2027-01-04', 'lunch', $recent);
        $this->planMeal('2026-11-04', 'lunch', $old);

        $component = Livewire::test(MealSlot::class, ['date' => '2027-01-08', 'mealType' => 'dinner']);
        $this->assertCount(0, $component->viewData('suggestedRecipes'));

        $component->call('toggleSelector');
        $this->assertSame([$favorite->id, $never->id, $old->id], $component->viewData('suggestedRecipes')->modelKeys());
    }

    private function openGenerator(): Testable
    {
        return Livewire::test(MenuGenerator::class)->call('open', self::WEEK);
    }

    /**
     * @param  array<int, array<string, mixed>>  $meals
     */
    private function openGeneratorWith(array $meals): Testable
    {
        AiRequest::factory()->completed(['meals' => $meals])->create([
            'household_id' => $this->user->household_id,
            'type' => AiRequestType::WeeklyMenu,
            'payload' => ['week_start' => self::WEEK],
        ]);

        return $this->openGenerator();
    }

    private function recipe(string $name): Recipe
    {
        return Recipe::factory()->create(['user_id' => $this->user->id, 'name' => $name]);
    }

    private function planMeal(string $date, string $mealType, Recipe $recipe): void
    {
        MenuItem::create([
            'household_id' => $this->user->household_id,
            'user_id' => $this->user->id,
            'date' => $date,
            'meal_type' => $mealType,
            'recipe_id' => $recipe->id,
        ]);
    }

    /**
     * @param  array<int, string>  $ingredients
     * @return array<string, mixed>
     */
    private function meal(string $slot, ?int $recipeId, string $name, array $ingredients = []): array
    {
        return ['slot' => $slot, 'recipe_id' => $recipeId, 'name' => $name, 'ingredients' => $ingredients, 'reason' => 'Perquè sí'];
    }
}
