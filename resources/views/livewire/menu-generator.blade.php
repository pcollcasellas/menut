<div>
    <flux:modal wire:model="showModal" class="w-full md:max-w-2xl">
        <div class="space-y-5">
            <div class="pr-8">
                <flux:heading size="lg">Generar menú</flux:heading>
                <flux:text class="mt-1">La IA mira els menús anteriors, {{ auth()->user()->household->school_menu_enabled ? 'les vostres receptes i el menú de l\'escola' : 'i les vostres receptes' }}, i proposa plats per als àpats que queden buits.</flux:text>
            </div>

            @if($errorMessage)
                <div class="rounded-lg border border-terracotta-200 bg-terracotta-50 px-4 py-3 text-sm text-terracotta-800" role="alert">{{ $errorMessage }}</div>
            @endif

            @if($aiRequestId)
                <div wire:poll.2s="checkRequest" class="py-8 text-center" role="status">
                    <flux:icon.sparkles class="mx-auto mb-3 animate-pulse text-forest-600" />
                    <flux:heading>Pensant el menú…</flux:heading>
                    <flux:text class="mt-1">Pot trigar un parell de minuts. Pots tancar aquesta finestra i tornar-hi més tard.</flux:text>
                </div>
            @elseif($suggestions !== [])
                <div class="space-y-4">
                    @foreach(collect($suggestions)->groupBy(fn ($suggestion) => explode('_', $suggestion['slot'])[0]) as $date => $meals)
                        <div wire:key="day-{{ $date }}">
                            <h3 class="mb-2 text-sm font-semibold first-letter:uppercase text-stone-800">{{ \Carbon\Carbon::parse($date)->translatedFormat('l j F') }}</h3>
                            <div class="grid gap-3 sm:grid-cols-2">
                                @foreach($meals as $meal)
                                    @php([, $mealType] = \App\Services\Ai\MenuPlanner::parseSlot($meal['slot']))
                                    <div wire:key="meal-{{ $meal['slot'] }}" class="rounded-lg border border-stone-200 bg-white p-3">
                                        <label for="choice-{{ $meal['slot'] }}" class="text-xs font-medium uppercase tracking-wide text-stone-600">{{ $mealType->label() }}</label>
                                        <select id="choice-{{ $meal['slot'] }}" wire:model.live="choices.{{ $meal['slot'] }}" class="mt-1 block min-h-[44px] w-full rounded-lg border-stone-300 text-sm text-stone-800 focus:border-forest-500 focus:ring-forest-500">
                                            <option value="suggestion">{{ $meal['name'] }}{{ $meal['recipe_id'] === null ? ' (nova)' : '' }}</option>
                                            <option value="">Deixar-ho buit</option>
                                            <optgroup label="Canviar per">
                                                @foreach($this->recipesByType->get($mealType->recipeType()->value, []) as $recipe)
                                                    @if($recipe->id !== $meal['recipe_id'])
                                                        <option value="{{ $recipe->id }}">{{ $recipe->name }}</option>
                                                    @endif
                                                @endforeach
                                            </optgroup>
                                        </select>
                                        @if(($choices[$meal['slot']] ?? '') === 'suggestion')
                                            <p class="mt-2 text-xs text-stone-600">{{ $meal['reason'] }}</p>
                                            @if($meal['recipe_id'] === null && $meal['ingredients'] !== [])
                                                <p class="mt-1 text-xs text-stone-600"><span class="font-medium">Ingredients:</span> {{ implode(', ', $meal['ingredients']) }}</p>
                                            @endif
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>

                <flux:input wire:model="notes" label="Vols canviar alguna cosa?" placeholder="Menys carn, dijous sopem fora…" maxlength="500" />

                <div class="flex flex-col justify-end gap-3 sm:flex-row">
                    <flux:button wire:click="discard" variant="ghost">Descartar</flux:button>
                    <flux:button wire:click="generate" variant="outline" icon="arrow-path">Tornar a generar</flux:button>
                    <flux:button wire:click="apply" variant="primary">Afegir al menú</flux:button>
                </div>
            @elseif($this->emptySlots === [])
                <p class="rounded-lg bg-stone-50 p-6 text-center text-sm text-stone-700">No queda cap àpat buit per omplir en aquesta setmana.</p>
            @else
                <form wire:submit="generate" class="space-y-4">
                    <flux:text>Hi ha {{ count($this->emptySlots) }} {{ count($this->emptySlots) === 1 ? 'àpat buit' : 'àpats buits' }}. El que ja heu omplert no es toca.</flux:text>
                    <flux:textarea wire:model="notes" label="Indicacions (opcional)" placeholder="Dijous no hi som, aquesta setmana més peix…" rows="2" maxlength="500" />
                    <flux:error name="notes" />
                    <div class="flex justify-end">
                        <flux:button type="submit" variant="primary" icon="sparkles">Generar proposta</flux:button>
                    </div>
                </form>
            @endif
        </div>
    </flux:modal>
</div>
