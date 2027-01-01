<?php

namespace App\Livewire;

use App\Enums\AiRequestStatus;
use App\Enums\AiRequestType;
use App\Jobs\ExtractSchoolMenu;
use App\Livewire\Concerns\BelongsToHousehold;
use App\Models\AiRequest;
use App\Models\SchoolMenuDay;
use App\Services\Ai\ClaudeClient;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

class SchoolMenuManager extends Component
{
    use BelongsToHousehold;
    use WithFileUploads;

    public string $month = '';

    public $document = null;

    #[Locked]
    public ?int $aiRequestId = null;

    public bool $editing = false;

    /**
     * @var array<int, array{date: string, dishes: string, snack: string, is_closed: bool, note: string}>
     */
    public array $days = [];

    public ?string $errorMessage = null;

    public ?string $successMessage = null;

    public function mount(): void
    {
        $this->month = Carbon::now()->format('Y-m');

        $openRequest = AiRequest::latestOpen($this->householdId(), AiRequestType::SchoolMenu);

        if ($openRequest) {
            $this->aiRequestId = $openRequest->id;
            $this->checkRequest();
        }
    }

    /**
     * @return Collection<int, SchoolMenuDay>
     */
    #[Computed]
    public function savedDays(): Collection
    {
        return $this->monthQuery()->orderBy('date')->get();
    }

    #[Computed]
    public function isProcessing(): bool
    {
        return $this->aiRequestId !== null;
    }

    public function previousMonth(): void
    {
        $this->changeMonth(-1);
    }

    public function nextMonth(): void
    {
        $this->changeMonth(1);
    }

    public function updatedDocument(): void
    {
        $this->errorMessage = null;
        $this->successMessage = null;

        $this->validate(
            ['document' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:10240'],
            [
                'document.mimes' => 'El fitxer ha de ser una foto (JPG, PNG o WebP) o un PDF.',
                'document.max' => 'El fitxer no pot passar de 10 MB.',
            ],
        );

        if (! ClaudeClient::isConfigured()) {
            $this->errorMessage = 'Falta configurar la clau de l\'API de Claude. Mentrestant pots omplir el menú a mà.';
            $this->document = null;

            return;
        }

        if ($this->isProcessing) {
            return;
        }

        $aiRequest = AiRequest::create([
            'household_id' => $this->householdId(),
            'user_id' => auth()->id(),
            'type' => AiRequestType::SchoolMenu,
            'status' => AiRequestStatus::Pending,
            'payload' => [
                'mime_type' => $this->document->getMimeType(),
                'path' => $this->document->store('school-menus', 'local'),
            ],
        ]);

        $this->document = null;
        $this->aiRequestId = $aiRequest->id;
        unset($this->isProcessing);

        ExtractSchoolMenu::dispatch($aiRequest);
    }

    public function checkRequest(): void
    {
        if ($this->aiRequestId === null) {
            return;
        }

        $aiRequest = AiRequest::where('household_id', $this->householdId())->find($this->aiRequestId);

        if ($aiRequest?->isPending()) {
            return;
        }

        $this->aiRequestId = null;
        unset($this->isProcessing);

        if ($aiRequest?->status !== AiRequestStatus::Completed) {
            $this->errorMessage = $aiRequest->error ?? 'La lectura ha trigat massa. Torna-ho a provar.';
            $aiRequest?->consume();

            return;
        }

        $this->days = array_map($this->toFormRow(...), $aiRequest->result['days']);
        $this->month = substr($this->days[0]['date'], 0, 7);
        $this->editing = true;
    }

    public function editMonth(): void
    {
        $saved = $this->savedDays->keyBy(fn (SchoolMenuDay $day) => $day->date->format('Y-m-d'));
        $start = Carbon::createFromFormat('!Y-m', $this->month);

        $this->days = collect(range(1, $start->daysInMonth))
            ->map(fn (int $number) => $start->copy()->day($number))
            ->filter(fn (Carbon $date) => $date->isWeekday() || $saved->has($date->format('Y-m-d')))
            ->map(fn (Carbon $date) => $this->toFormRow(
                $saved->get($date->format('Y-m-d'))?->only(['dishes', 'snack', 'is_closed', 'note']) ?? [],
                $date->format('Y-m-d'),
            ))
            ->values()
            ->all();

        $this->resetMessages();
        $this->editing = true;
    }

    public function removeDay(int $index): void
    {
        unset($this->days[$index]);
        $this->days = array_values($this->days);
    }

    public function save(): void
    {
        $this->validate([
            'days' => 'array|max:70',
            'days.*.date' => 'required|date_format:Y-m-d|distinct',
            'days.*.dishes' => 'nullable|string|max:1000',
            'days.*.snack' => 'nullable|string|max:255',
            'days.*.is_closed' => 'boolean',
            'days.*.note' => 'nullable|string|max:255',
        ], [
            'days.*.date.required' => 'Falta la data.',
            'days.*.date.date_format' => 'La data no és vàlida.',
            'days.*.date.distinct' => 'Hi ha dos dies amb la mateixa data.',
        ]);

        foreach ($this->days as $day) {
            $this->saveDay($day);
        }

        AiRequest::latestOpen($this->householdId(), AiRequestType::SchoolMenu)?->consume();

        $this->editing = false;
        $this->days = [];
        $this->resetMessages();
        $this->successMessage = 'Menú de l\'escola desat.';
        unset($this->savedDays);
    }

    public function cancel(): void
    {
        AiRequest::latestOpen($this->householdId(), AiRequestType::SchoolMenu)?->consume();

        $this->editing = false;
        $this->days = [];
        $this->resetValidation();
    }

    public function deleteMonth(): void
    {
        $this->monthQuery()->delete();
        $this->resetMessages();
        unset($this->savedDays);
    }

    public function render()
    {
        return view('livewire.school-menu-manager', [
            'monthDate' => Carbon::createFromFormat('!Y-m', $this->month),
        ]);
    }

    /**
     * @param  array{date: string, dishes: ?string, snack: ?string, is_closed: bool, note: ?string}  $day
     */
    private function saveDay(array $day): void
    {
        $dishes = $day['is_closed'] ? [] : array_values(array_filter(array_map('trim', explode("\n", $day['dishes'] ?? ''))));
        $existing = SchoolMenuDay::where('household_id', $this->householdId())
            ->whereDate('date', $day['date'])
            ->first();

        if (! $day['is_closed'] && $dishes === []) {
            $existing?->delete();

            return;
        }

        ($existing ?? new SchoolMenuDay(['household_id' => $this->householdId(), 'date' => $day['date']]))
            ->fill([
                'dishes' => $dishes,
                'snack' => $day['is_closed'] ? null : (trim($day['snack'] ?? '') ?: null),
                'is_closed' => $day['is_closed'],
                'note' => trim($day['note'] ?? '') ?: null,
            ])
            ->save();
    }

    /**
     * @param  array<string, mixed>  $day
     * @return array{date: string, dishes: string, snack: string, is_closed: bool, note: string}
     */
    private function toFormRow(array $day, ?string $date = null): array
    {
        return [
            'date' => is_string($date) ? $date : $day['date'],
            'dishes' => implode("\n", $day['dishes'] ?? []),
            'snack' => $day['snack'] ?? '',
            'is_closed' => $day['is_closed'] ?? false,
            'note' => $day['note'] ?? '',
        ];
    }

    private function changeMonth(int $months): void
    {
        $this->month = Carbon::createFromFormat('!Y-m', $this->month)->addMonths($months)->format('Y-m');
        $this->resetMessages();
        unset($this->savedDays);
    }

    private function resetMessages(): void
    {
        $this->errorMessage = null;
        $this->successMessage = null;
    }

    private function monthQuery(): Builder
    {
        $start = Carbon::createFromFormat('!Y-m', $this->month);

        return SchoolMenuDay::where('household_id', $this->householdId())
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $start->copy()->endOfMonth());
    }
}
