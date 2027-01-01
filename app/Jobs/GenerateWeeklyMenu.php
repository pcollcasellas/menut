<?php

namespace App\Jobs;

use App\Models\AiRequest;
use App\Services\Ai\AiException;
use App\Services\Ai\MenuPlanner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class GenerateWeeklyMenu implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 200;

    public function __construct(public AiRequest $aiRequest) {}

    public function handle(MenuPlanner $planner): void
    {
        $payload = $this->aiRequest->payload;

        try {
            $this->aiRequest->complete(['meals' => $planner->plan(
                $this->aiRequest->household_id,
                $payload['week_start'],
                $payload['slots'],
                $payload['notes'] ?? '',
                $payload['rejected'] ?? [],
            )]);
        } catch (AiException $exception) {
            $this->aiRequest->fail($exception->getMessage());
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->aiRequest->fail('Hi ha hagut un error generant el menú. Torna-ho a provar.');
    }
}
