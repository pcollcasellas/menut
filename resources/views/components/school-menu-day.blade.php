@props(['day'])

<div {{ $attributes->class('rounded-lg bg-cream-100 px-3 py-2 text-xs text-bark-800') }}>
    <span class="font-semibold"><span aria-hidden="true">🎒</span> Escola</span>
    @if($day->is_closed)
        <span class="text-bark-700">{{ $day->note ?? 'No hi ha servei' }}</span>
    @else
        <ul class="mt-1 space-y-0.5 text-bark-700">
            @foreach($day->dishes as $dish)
                <li>{{ $dish }}</li>
            @endforeach
            @if($day->snack)
                <li><span class="font-medium">Berenar:</span> {{ $day->snack }}</li>
            @endif
        </ul>
    @endif
</div>
