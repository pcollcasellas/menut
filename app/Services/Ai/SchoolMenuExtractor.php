<?php

namespace App\Services\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class SchoolMenuExtractor
{
    public function __construct(private ClaudeClient $claude) {}

    /**
     * Read a monthly school menu from a photo or PDF.
     *
     * @return array{days: array<int, array{date: string, dishes: array<int, string>, snack: ?string, is_closed: bool, note: ?string}>}
     *
     * @throws AiException
     */
    public function extract(string $contents, string $mimeType): array
    {
        $data = $this->claude->structured(
            system: $this->instructions(),
            content: [
                [
                    'type' => $mimeType === 'application/pdf' ? 'document' : 'image',
                    'source' => [
                        'type' => 'base64',
                        'mediaType' => $mimeType,
                        'data' => base64_encode($contents),
                    ],
                ],
                ['type' => 'text', 'text' => 'Transcriu aquest menú escolar.'],
            ],
            schema: $this->schema(),
        );

        $days = $this->normalize($data);

        if ($days === []) {
            throw new AiException('No he trobat cap menú en aquest fitxer. Prova amb una foto més nítida.');
        }

        return ['days' => $days];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{date: string, dishes: array<int, string>, snack: ?string, is_closed: bool, note: ?string}>
     */
    private function normalize(array $data): array
    {
        $snacks = collect($data['weekly_snacks'] ?? [])->pluck('snack', 'weekday');
        $days = [];

        foreach ($data['days'] ?? [] as $day) {
            $date = (string) ($day['date'] ?? '');

            if (! Validator::make(['date' => $date], ['date' => 'required|date_format:Y-m-d'])->passes()) {
                continue;
            }

            $isClosed = (bool) ($day['is_closed'] ?? false);
            $dishes = collect($day['dishes'] ?? [])
                ->map(fn (string $dish) => Str::squish($dish))
                ->filter()
                ->values()
                ->all();

            if (! $isClosed && $dishes === []) {
                continue;
            }

            $snack = $day['snack'] ?? $snacks->get(CarbonImmutable::parse($date)->dayOfWeekIso);

            $days[$date] = [
                'date' => $date,
                'dishes' => $isClosed ? [] : $dishes,
                'snack' => $isClosed || blank($snack) ? null : Str::limit(Str::squish($snack), 250),
                'is_closed' => $isClosed,
                'note' => blank($day['note'] ?? null) ? null : Str::limit(Str::squish($day['note']), 250),
            ];
        }

        ksort($days);

        return array_values($days);
    }

    private function instructions(): string
    {
        $today = CarbonImmutable::now()->format('Y-m-d');

        return <<<PROMPT
        Transcrius menús escolars mensuals a dades estructurades. El fitxer és una foto o un PDF amb una graella de dies.

        - Avui és {$today}. Dedueix l'any i el mes del títol; si no hi surt l'any, tria el que faci coincidir els dies de la setmana amb els números i que sigui més proper a avui.
        - Crea una entrada per a cada dia amb contingut. Comprova que el dia de la setmana de la columna coincideix amb la data.
        - "dishes" són els plats en l'ordre del menú (primer, segon, postres), un per element, amb el text original. Si un plat ocupa dues línies, ajunta-les.
        - Els dies marcats com a festiu, vacances o sense servei porten is_closed = true, dishes buit i el motiu a "note".
        - Si hi ha un berenar que es repeteix cada setmana per columnes, posa'l a "weekly_snacks" (weekday: 1 = dilluns ... 7 = diumenge). Si el berenar és específic d'un dia, posa'l al "snack" d'aquell dia.
        - Ignora els peus de pàgina, la publicitat i les notes generals. No inventis plats: si no pots llegir un dia, no l'incloguis.
        - Si el fitxer no és un menú, retorna "days" buit.
        PROMPT;
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        $nullableString = ['anyOf' => [['type' => 'string'], ['type' => 'null']]];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['days', 'weekly_snacks'],
            'properties' => [
                'days' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['date', 'dishes', 'snack', 'is_closed', 'note'],
                        'properties' => [
                            'date' => ['type' => 'string', 'description' => 'Data en format AAAA-MM-DD'],
                            'dishes' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'snack' => $nullableString,
                            'is_closed' => ['type' => 'boolean'],
                            'note' => $nullableString,
                        ],
                    ],
                ],
                'weekly_snacks' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['weekday', 'snack'],
                        'properties' => [
                            'weekday' => ['type' => 'integer'],
                            'snack' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
