<?php

namespace Tests\Feature;

use App\Enums\AiRequestStatus;
use App\Jobs\ExtractSchoolMenu;
use App\Livewire\SchoolMenuManager;
use App\Livewire\WeeklyMenu;
use App\Models\AiRequest;
use App\Models\HouseholdInvitation;
use App\Models\SchoolMenuDay;
use App\Models\User;
use App\Services\Ai\AiException;
use App\Services\Ai\ClaudeClient;
use App\Services\Ai\SchoolMenuExtractor;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class SchoolMenuTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['services.anthropic.key' => 'test-key']);
        Carbon::setTestNow('2026-12-02 10:00');
    }

    public function test_page_requires_authentication(): void
    {
        $this->get('/school-menu')->assertRedirect('/login');
    }

    public function test_page_shows_the_manager(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/school-menu')
            ->assertOk()
            ->assertSeeLivewire(SchoolMenuManager::class);
    }

    public function test_uploading_a_pdf_queues_the_extraction(): void
    {
        Queue::fake();
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(SchoolMenuManager::class)
            ->set('document', UploadedFile::fake()->create('menu.pdf', 200, 'application/pdf'))
            ->assertHasNoErrors()
            ->assertSee('Llegint el menú');

        $aiRequest = AiRequest::sole();
        $this->assertSame($user->household_id, $aiRequest->household_id);
        $this->assertSame('application/pdf', $aiRequest->payload['mime_type']);
        Storage::disk('local')->assertExists($aiRequest->payload['path']);
        Queue::assertPushed(ExtractSchoolMenu::class);
    }

    public function test_rejects_unsupported_files(): void
    {
        Queue::fake();

        Livewire::actingAs(User::factory()->create())->test(SchoolMenuManager::class)
            ->set('document', UploadedFile::fake()->create('menu.docx', 20))
            ->assertHasErrors('document');

        $this->assertSame(0, AiRequest::count());
        Queue::assertNothingPushed();
    }

    public function test_explains_that_the_api_key_is_missing(): void
    {
        Queue::fake();
        config(['services.anthropic.key' => null]);

        Livewire::actingAs(User::factory()->create())->test(SchoolMenuManager::class)
            ->set('document', UploadedFile::fake()->create('menu.pdf', 20, 'application/pdf'))
            ->assertSee('Falta configurar la clau');

        Queue::assertNothingPushed();
    }

    public function test_extractor_combines_days_weekly_snacks_and_holidays(): void
    {
        $this->mockClaude([
            'days' => [
                ['date' => '2026-12-09', 'dishes' => ['Mongeta verda amb patata', "Llenties eco guisades \n amb verdures", ''], 'snack' => null, 'is_closed' => false, 'note' => null],
                ['date' => '2026-12-08', 'dishes' => ['FESTIU'], 'snack' => null, 'is_closed' => true, 'note' => 'Festiu'],
                ['date' => '2026-02-31', 'dishes' => ['Data impossible'], 'snack' => null, 'is_closed' => false, 'note' => null],
                ['date' => '2026-12-10', 'dishes' => [], 'snack' => null, 'is_closed' => false, 'note' => null],
            ],
            'weekly_snacks' => [['weekday' => 3, 'snack' => 'Pa amb formatge fresc'], ['weekday' => 2, 'snack' => 'Fruita']],
        ]);

        $result = app(SchoolMenuExtractor::class)->extract('pdf', 'application/pdf');

        $this->assertSame([
            ['date' => '2026-12-08', 'dishes' => [], 'snack' => null, 'is_closed' => true, 'note' => 'Festiu'],
            ['date' => '2026-12-09', 'dishes' => ['Mongeta verda amb patata', 'Llenties eco guisades amb verdures'], 'snack' => 'Pa amb formatge fresc', 'is_closed' => false, 'note' => null],
        ], $result['days']);
    }

    public function test_extractor_fails_when_there_is_no_menu_in_the_file(): void
    {
        $this->mockClaude(['days' => [], 'weekly_snacks' => []]);

        $this->expectException(AiException::class);

        app(SchoolMenuExtractor::class)->extract('image', 'image/jpeg');
    }

    public function test_job_stores_the_result_and_deletes_the_file(): void
    {
        $this->mockClaude([
            'days' => [['date' => '2026-12-09', 'dishes' => ['Arròs'], 'snack' => null, 'is_closed' => false, 'note' => null]],
            'weekly_snacks' => [],
        ]);
        $aiRequest = $this->pendingRequestWithFile();

        ExtractSchoolMenu::dispatchSync($aiRequest);

        $this->assertSame(AiRequestStatus::Completed, $aiRequest->refresh()->status);
        $this->assertSame(['Arròs'], $aiRequest->result['days'][0]['dishes']);
        Storage::disk('local')->assertMissing('school-menus/menu.pdf');
    }

    public function test_job_stores_a_readable_error_when_the_ai_fails(): void
    {
        $this->mock(ClaudeClient::class, fn (MockInterface $mock) => $mock->shouldReceive('structured')->andThrow(new AiException('Sense saldo.')));
        $aiRequest = $this->pendingRequestWithFile();

        ExtractSchoolMenu::dispatchSync($aiRequest);

        $this->assertSame(AiRequestStatus::Failed, $aiRequest->refresh()->status);
        $this->assertSame('Sense saldo.', $aiRequest->error);
        Storage::disk('local')->assertMissing('school-menus/menu.pdf');
    }

    public function test_job_marks_the_request_as_failed_on_unexpected_errors(): void
    {
        $aiRequest = $this->pendingRequestWithFile();

        (new ExtractSchoolMenu($aiRequest))->failed(new RuntimeException('boom'));

        $this->assertSame(AiRequestStatus::Failed, $aiRequest->refresh()->status);
        $this->assertStringNotContainsString('boom', $aiRequest->error);
    }

    public function test_completed_extraction_can_be_reviewed_and_saved(): void
    {
        $user = User::factory()->create();
        $aiRequest = AiRequest::factory()->completed(['days' => [
            ['date' => '2026-12-09', 'dishes' => ['Mongeta', 'Llenties'], 'snack' => 'Pa', 'is_closed' => false, 'note' => null],
            ['date' => '2026-12-08', 'dishes' => [], 'snack' => null, 'is_closed' => true, 'note' => 'Festiu'],
        ]])->create(['household_id' => $user->household_id]);

        Livewire::actingAs($user)->test(SchoolMenuManager::class)
            ->assertSet('editing', true)
            ->assertSet('month', '2026-12')
            ->set('days.0.dishes', "Mongeta verda\n\nLlenties")
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('editing', false)
            ->assertSee('Mongeta verda');

        $day = SchoolMenuDay::where('household_id', $user->household_id)->whereDate('date', '2026-12-09')->sole();
        $this->assertSame(['Mongeta verda', 'Llenties'], $day->dishes);
        $this->assertTrue(SchoolMenuDay::whereDate('date', '2026-12-08')->sole()->is_closed);
        $this->assertNotNull($aiRequest->refresh()->consumed_at);
    }

    public function test_saving_again_replaces_existing_days_and_empty_days_are_deleted(): void
    {
        $user = User::factory()->create();
        SchoolMenuDay::factory()->create(['household_id' => $user->household_id, 'date' => '2026-12-09']);
        SchoolMenuDay::factory()->create(['household_id' => $user->household_id, 'date' => '2026-12-10']);

        $component = Livewire::actingAs($user)->test(SchoolMenuManager::class)->call('editMonth');
        $indexes = collect($component->get('days'))->pluck('date')->flip();

        $component
            ->set("days.{$indexes['2026-12-09']}.dishes", 'Arròs')
            ->set("days.{$indexes['2026-12-10']}.dishes", '')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['Arròs'], SchoolMenuDay::sole()->dishes);
    }

    public function test_cannot_save_repeated_dates(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(SchoolMenuManager::class)
            ->call('editMonth')
            ->set('days.1.date', '2026-12-01')
            ->call('save')
            ->assertHasErrors('days.1.date');

        $this->assertSame(0, SchoolMenuDay::count());
    }

    public function test_lost_requests_stop_waiting(): void
    {
        $user = User::factory()->create();
        $aiRequest = AiRequest::factory()->create(['household_id' => $user->household_id]);
        $component = Livewire::actingAs($user)->test(SchoolMenuManager::class)->assertSee('Llegint el menú');

        Carbon::setTestNow(now()->addMinutes(6));

        $component->call('checkRequest')->assertSee('ha trigat massa');
        $this->assertNotNull($aiRequest->refresh()->consumed_at);
    }

    public function test_school_menu_is_private_to_the_household(): void
    {
        $user = User::factory()->create();
        $other = SchoolMenuDay::factory()->create(['date' => '2026-12-02', 'dishes' => ['Plat d\'una altra llar']]);
        AiRequest::factory()->completed(['days' => []])->create();

        Livewire::actingAs($user)->test(SchoolMenuManager::class)
            ->assertSet('editing', false)
            ->assertDontSee('Plat d\'una altra llar')
            ->call('deleteMonth');

        Livewire::test(WeeklyMenu::class)->assertDontSee('Plat d\'una altra llar');
        $this->assertModelExists($other);
    }

    public function test_weekly_menu_shows_the_school_menu(): void
    {
        $user = User::factory()->create();
        SchoolMenuDay::factory()->create(['household_id' => $user->household_id, 'date' => '2026-12-02', 'dishes' => ['Rap al forn']]);
        SchoolMenuDay::factory()->closed('Vacances')->create(['household_id' => $user->household_id, 'date' => '2026-12-06']);
        SchoolMenuDay::factory()->create(['household_id' => $user->household_id, 'date' => '2026-12-07', 'dishes' => ['La setmana vinent']]);

        Livewire::actingAs($user)->test(WeeklyMenu::class)
            ->assertSee('Rap al forn')
            ->assertSee('Vacances')
            ->assertDontSee('La setmana vinent');
    }

    public function test_school_menu_moves_to_the_new_household_when_accepting_an_invitation(): void
    {
        $inviter = User::factory()->create();
        $guest = User::factory()->create();
        SchoolMenuDay::factory()->create(['household_id' => $inviter->household_id, 'date' => '2026-12-02', 'dishes' => ['Original']]);
        SchoolMenuDay::factory()->create(['household_id' => $guest->household_id, 'date' => '2026-12-02', 'dishes' => ['Repetit']]);
        SchoolMenuDay::factory()->create(['household_id' => $guest->household_id, 'date' => '2026-12-03', 'dishes' => ['Nou']]);
        $invitation = HouseholdInvitation::create([
            'household_id' => $inviter->household_id,
            'invited_by' => $inviter->id,
            'token' => 'token',
            'expires_at' => now()->addDay(),
        ]);

        $this->actingAs($guest)->post(route('household.invitation.accept', $invitation->token))->assertRedirect();

        $this->assertSame(
            [['Original'], ['Nou']],
            SchoolMenuDay::where('household_id', $inviter->household_id)->orderBy('date')->get()->pluck('dishes')->all(),
        );
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function mockClaude(array $response): void
    {
        $this->mock(ClaudeClient::class, fn (MockInterface $mock) => $mock->shouldReceive('structured')->once()->andReturn($response));
    }

    private function pendingRequestWithFile(): AiRequest
    {
        Storage::disk('local')->put('school-menus/menu.pdf', 'contingut');

        return AiRequest::factory()->create(['payload' => ['path' => 'school-menus/menu.pdf', 'mime_type' => 'application/pdf']]);
    }
}
