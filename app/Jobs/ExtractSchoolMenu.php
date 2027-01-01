<?php

namespace App\Jobs;

use App\Models\AiRequest;
use App\Services\Ai\AiException;
use App\Services\Ai\SchoolMenuExtractor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ExtractSchoolMenu implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 200;

    public function __construct(public AiRequest $aiRequest) {}

    public function handle(SchoolMenuExtractor $extractor): void
    {
        $path = $this->aiRequest->payload['path'];

        try {
            $contents = Storage::disk('local')->get($path);

            if ($contents === null) {
                throw new AiException('No s\'ha trobat el fitxer. Torna\'l a pujar.');
            }

            $this->aiRequest->complete($extractor->extract($contents, $this->aiRequest->payload['mime_type']));
        } catch (AiException $exception) {
            $this->aiRequest->fail($exception->getMessage());
        } finally {
            Storage::disk('local')->delete($path);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Storage::disk('local')->delete($this->aiRequest->payload['path']);

        $this->aiRequest->fail('Hi ha hagut un error llegint el menú. Torna-ho a provar.');
    }
}
