<?php

namespace App\Services\Ai;

use App\Enums\MealType;
use App\Models\MenuItem;
use App\Models\Recipe;
use App\Models\SchoolMenuDay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class MenuPlanner
{
    private const HISTORY_WEEKS = 8;

    public function __construct(private ClaudeClient $claude) {}

    /**
     * Slots of the week without a meal, from today onwards.
     *
     * @param  array<int, MealType>  $mealTypes
     * @return array<int, string> Slots as "2027-01-04_lunch"
     */
    public static function emptySlots(int $householdId, string $weekStart, array $mealTypes): array
    {
        $start = CarbonImmutable::parse($weekStart);
        $taken = MenuItem::where('household_id', $householdId)
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $start->addDays(6))
            ->get()
            ->map(fn (MenuItem $item) => $item->date->format('Y-m-d').'_'.$item->meal_type->value);

        return collect(range(0, 6))
            ->map(fn (int $offset) => $start->addDays($offset))
            ->filter(fn (CarbonImmutable $date) => $date->greaterThanOrEqualTo(today()))
            ->flatMap(fn (CarbonImmutable $date) => array_map(
                fn (MealType $mealType) => $date->format('Y-m-d').'_'.$mealType->value,
                $mealTypes,
            ))
            ->diff($taken)
            ->values()
            ->all();
    }

    /**
     * @return array{0: string, 1: MealType}
     */
    public static function parseSlot(string $slot): array
    {
        [$date, $mealType] = explode('_', $slot, 2);

        return [$date, MealType::from($mealType)];
    }

    /**
     * Propose a meal for every given slot.
     *
     * @param  array<int, string>  $slots
     * @param  array<int, string>  $rejected  Dish names of a previous proposal
     * @return array<int, array{slot: string, recipe_id: ?int, name: string, ingredients: array<int, string>, reason: string}>
     *
     * @throws AiException
     */
    public function plan(int $householdId, string $weekStart, array $slots, string $notes = '', array $rejected = []): array
    {
        $recipes = Recipe::where('household_id', $householdId)->with('ingredientItems')->orderBy('name')->get();

        $data = $this->claude->structured(
            system: $this->instructions(),
            content: [['type' => 'text', 'text' => $this->context($householdId, $weekStart, $slots, $recipes, $notes, $rejected)]],
            schema: $this->schema($slots),
        );

        $suggestions = $this->normalize($data['meals'] ?? [], $slots, $recipes->keyBy('id'));

        if ($suggestions === []) {
            throw new AiException('La IA no ha proposat cap àpat. Torna-ho a provar.');
        }

        return $suggestions;
    }

    /**
     * @param  array<int, array<string, mixed>>  $meals
     * @param  array<int, string>  $slots
     * @param  Collection<int, Recipe>  $recipes
     * @return array<int, array{slot: string, recipe_id: ?int, name: string, ingredients: array<int, string>, reason: string}>
     */
    private function normalize(array $meals, array $slots, Collection $recipes): array
    {
        $suggestions = [];

        foreach ($meals as $meal) {
            $slot = $meal['slot'] ?? '';
            $name = Str::limit(Str::squish($meal['name'] ?? ''), 250);

            if (! in_array($slot, $slots, true)) {
                continue;
            }

            $recipeType = self::parseSlot($slot)[1]->recipeType();
            $recipe = $recipes->get($meal['recipe_id'] ?? 0)
                ?? $recipes->first(fn (Recipe $recipe) => Str::lower($recipe->name) === Str::lower($name) && $recipe->type === $recipeType);

            if ($recipe && $recipe->type !== $recipeType) {
                continue;
            }

            if (! $recipe && $name === '') {
                continue;
            }

            $suggestions[$slot] = [
                'slot' => $slot,
                'recipe_id' => $recipe?->id,
                'name' => $recipe?->name ?? $name,
                'ingredients' => $recipe ? [] : collect($meal['ingredients'] ?? [])
                    ->map(fn (string $ingredient) => Str::limit(Str::ucfirst(Str::squish($ingredient)), 250))
                    ->filter()
                    ->unique(fn (string $ingredient) => Str::lower($ingredient))
                    ->values()
                    ->all(),
                'reason' => Str::limit(Str::squish($meal['reason'] ?? ''), 250),
            ];
        }

        return collect($slots)->map(fn (string $slot) => $suggestions[$slot] ?? null)->filter()->values()->all();
    }

    /**
     * @param  array<int, string>  $slots
     * @param  Collection<int, Recipe>  $recipes
     * @param  array<int, string>  $rejected
     */
    private function context(int $householdId, string $weekStart, array $slots, Collection $recipes, string $notes, array $rejected): string
    {
        $start = CarbonImmutable::parse($weekStart);
        $end = $start->addDays(6);

        $menuLine = fn (MenuItem $item) => "{$item->date->format('Y-m-d')} ({$this->weekday($item->date)}) {$item->meal_type->label()}: {$item->recipe?->name}";
        $menuItems = fn (CarbonImmutable $from, CarbonImmutable $to) => MenuItem::with('recipe')
            ->where('household_id', $householdId)
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->orderBy('date')
            ->get()
            ->map($menuLine);

        $schoolDays = SchoolMenuDay::where('household_id', $householdId)
            ->where('is_closed', false)
            ->whereDate('date', '>=', $start)
            ->whereDate('date', '<=', $end)
            ->orderBy('date')
            ->get()
            ->map(fn (SchoolMenuDay $day) => "{$day->date->format('Y-m-d')} ({$this->weekday($day->date)}): ".implode(', ', $day->dishes));

        $sections = [
            'forats_per_omplir' => collect($slots)->map(function (string $slot) {
                [$date, $mealType] = self::parseSlot($slot);

                return "{$slot} ({$this->weekday(CarbonImmutable::parse($date))}, {$mealType->label()})";
            }),
            'ja_planificat_aquesta_setmana' => $menuItems($start, $end),
            'dinar_escolar' => $schoolDays,
            'menus_anteriors' => $menuItems($start->subWeeks(self::HISTORY_WEEKS), $start->subDay()),
            'receptes' => $recipes->map(fn (Recipe $recipe) => "id {$recipe->id} [{$recipe->type->label()}]".($recipe->is_favorite ? ' [preferida]' : '')." {$recipe->name}".
                ($recipe->ingredientItems->isNotEmpty() ? ' ('.$recipe->ingredientItems->pluck('name')->implode(', ').')' : '')),
            'proposta_rebutjada' => collect($rejected),
            'indicacions_de_la_familia' => collect([trim($notes)])->filter(),
        ];

        return collect($sections)
            ->filter(fn (Collection $lines) => $lines->isNotEmpty())
            ->map(fn (Collection $lines, string $tag) => "<{$tag}>\n{$lines->implode("\n")}\n</{$tag}>")
            ->implode("\n\n");
    }

    private function weekday(\DateTimeInterface $date): string
    {
        return CarbonImmutable::instance($date)->locale('ca')->dayName;
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
        Planifiques el menú setmanal d'una família catalana. Omple cada forat de <forats_per_omplir> amb un plat.

        - Fes servir sobretot les receptes de la llista, amb el seu id. Els menús anteriors mostren què els agrada i amb quina freqüència: respecta els costums que hi vegis (per exemple, un plat fix un dia concret), dona prioritat a les preferides i a les que fa temps que no surten, i evita el que han menjat la setmana anterior.
        - Com a molt una quarta part dels plats poden ser nous. Si hi ha poques receptes, en pots proposar més per no repetir. Els nous porten recipe_id null, un nom curt en català i els ingredients principals per comprar. Han de ser senzills i de temporada.
        - No repeteixis cap plat dins la setmana, comptant el que ja està planificat.
        - Equilibra la setmana: verdura cada dia i una rotació de llegum, peix, carn blanca, ous i pasta o arròs. Sopars més lleugers que els dinars.
        - El <dinar_escolar> és el que un membre de la família ja ha menjat al migdia. El sopar d'aquell dia l'ha de complementar, sense repetir la proteïna ni el plat principal.
        - Els forats d'esmorzar només poden portar receptes o plats d'esmorzar; la resta, receptes d'àpats.
        - Les <indicacions_de_la_familia> passen per davant de les altres normes. Si demanen deixar un àpat buit, no l'incloguis.
        - Si hi ha <proposta_rebutjada>, proposa plats diferents.
        - "reason" és una frase molt curta en català que explica la tria, per exemple "Fa un mes que no en feu" o "A l'escola ha menjat llegum".
        PROMPT;
    }

    /**
     * @param  array<int, string>  $slots
     * @return array<string, mixed>
     */
    private function schema(array $slots): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['meals'],
            'properties' => [
                'meals' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['slot', 'recipe_id', 'name', 'ingredients', 'reason'],
                        'properties' => [
                            'slot' => ['type' => 'string', 'enum' => $slots],
                            'recipe_id' => ['anyOf' => [['type' => 'integer'], ['type' => 'null']]],
                            'name' => ['type' => 'string'],
                            'ingredients' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'reason' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
