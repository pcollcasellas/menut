<div class="space-y-8">
    @foreach($days as $title => $day)
        <section wire:key="day-{{ $day['date']->format('Y-m-d') }}">
            <div class="mb-3 flex items-baseline gap-3">
                <h2 class="text-xl font-semibold text-stone-800">{{ $title }}</h2>
                <span class="text-sm text-stone-600">{{ $day['date']->translatedFormat('l, j F') }}</span>
            </div>

            <div class="overflow-hidden rounded-lg border border-stone-200 bg-white divide-y divide-stone-200">
                @foreach($day['meals'] as $meal)
                    <div class="p-4">
                        <div class="text-sm text-stone-600">{{ $meal['type']->label() }}</div>
                        @if($meal['item'])
                            <div class="text-lg font-semibold text-stone-800">{{ $meal['item']->label() }}</div>
                            @php($recipe = $meal['item']->recipe)
                            @if($recipe && ($recipe->ingredientItems->isNotEmpty() || $recipe->instructions))
                                <details class="mt-1">
                                    <summary class="flex min-h-[44px] cursor-pointer items-center text-sm font-medium text-forest-700">Veure la recepta</summary>
                                    @if($recipe->ingredientItems->isNotEmpty())
                                        <p class="text-sm text-stone-700"><span class="font-medium">Ingredients:</span> {{ $recipe->ingredientItems->pluck('name')->implode(', ') }}</p>
                                    @endif
                                    @if($recipe->instructions)
                                        <p class="mt-2 whitespace-pre-line text-sm text-stone-700">{{ $recipe->instructions }}</p>
                                    @endif
                                </details>
                            @endif
                        @else
                            <a href="{{ route('dashboard') }}" wire:navigate class="flex min-h-[44px] items-center text-sm font-medium text-forest-700 hover:underline">Encara no hi ha res. Planifica-ho</a>
                        @endif
                    </div>
                @endforeach
                @if($day['school'])
                    <div class="p-4">
                        <x-school-menu-day :day="$day['school']" class="text-sm" />
                    </div>
                @endif
            </div>
        </section>
    @endforeach
</div>
