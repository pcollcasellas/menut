<?php

namespace Tests\Feature;

use App\Livewire\TodayMenu;
use App\Livewire\WeeklyMenu;
use App\Models\SchoolMenuDay;
use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\Ai\MenuPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

class SchoolMenuSettingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        SchoolMenuDay::factory()->create(['household_id' => $this->user->household_id, 'dishes' => ['Rap al forn']]);
    }

    public function test_school_menu_is_shown_by_default(): void
    {
        $this->get('/dashboard')->assertSee('Rap al forn')->assertSee(route('school-menu'));
        $this->get('/today')->assertSee('Rap al forn');
        $this->assertStringContainsString('Rap al forn', $this->plannerPrompt());
    }

    public function test_turning_it_off_hides_it_everywhere_and_keeps_the_data(): void
    {
        Livewire::test('profile.menu-settings-form')
            ->assertSet('schoolMenuEnabled', true)
            ->set('schoolMenuEnabled', false)
            ->call('updateMenuSettings')
            ->assertRedirect(route('profile'));

        $this->actingAs($this->user->fresh());

        Livewire::test(WeeklyMenu::class)->assertDontSee('Rap al forn');
        Livewire::test(TodayMenu::class)->assertDontSee('Rap al forn');
        $this->get('/dashboard')->assertDontSee(route('school-menu'));
        $this->get('/school-menu')->assertOk()->assertSee('està desactivat')->assertDontSee('Pujar foto');
        $this->assertStringNotContainsString('Rap al forn', $this->plannerPrompt());
        $this->assertSame(1, SchoolMenuDay::count());

        Livewire::test('profile.menu-settings-form')->set('schoolMenuEnabled', true)->call('updateMenuSettings');

        Livewire::test(WeeklyMenu::class)->assertSee('Rap al forn');
    }

    public function test_setting_is_shared_by_the_household_only(): void
    {
        $partner = User::factory()->create(['household_id' => $this->user->household_id]);
        $stranger = User::factory()->create();

        Livewire::test('profile.menu-settings-form')->set('schoolMenuEnabled', false)->call('updateMenuSettings');

        $this->assertFalse($partner->fresh()->household->school_menu_enabled);
        $this->assertTrue($stranger->fresh()->household->school_menu_enabled);
    }

    public function test_saving_without_changing_it_does_not_reload_the_page(): void
    {
        Livewire::test('profile.menu-settings-form')
            ->set('showBreakfast', true)
            ->call('updateMenuSettings')
            ->assertNoRedirect()
            ->assertDispatched('menu-settings-updated');
    }

    private function plannerPrompt(): string
    {
        $prompt = '';
        $this->mock(ClaudeClient::class, function (MockInterface $mock) use (&$prompt) {
            $mock->shouldReceive('structured')->andReturnUsing(function (string $system, array $content) use (&$prompt) {
                $prompt = $content[0]['text'];

                return ['meals' => [['slot' => today()->format('Y-m-d').'_dinner', 'recipe_id' => null, 'name' => 'Truita', 'ingredients' => [], 'reason' => '']]];
            });
        });

        app(MenuPlanner::class)->plan(
            $this->user->household_id,
            today()->startOfWeek()->format('Y-m-d'),
            [today()->format('Y-m-d').'_dinner'],
        );

        return $prompt;
    }
}
