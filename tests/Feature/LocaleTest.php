<?php

namespace Tests\Feature;

use App\Livewire\WeeklyMenu;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_dates_stay_in_catalan_after_a_livewire_update(): void
    {
        Carbon::setTestNow('2027-01-06');

        Livewire::actingAs(User::factory()->create())->test(WeeklyMenu::class)
            ->assertSee('gener')
            ->call('$refresh')
            ->assertSee('gener')
            ->assertDontSee('January');
    }
}
