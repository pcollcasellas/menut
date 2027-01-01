@php
    $links = [
        'today' => ['Avui', 'sun'],
        'dashboard' => ['Menú', 'calendar-days'],
        'shopping-list' => ['Compra', 'shopping-cart'],
        'recipes' => ['Receptes', 'book-open'],
        'school-menu' => ['Escola', 'academic-cap'],
    ];

    if (! auth()->user()->household->school_menu_enabled) {
        unset($links['school-menu']);
    }
@endphp

<nav aria-label="Navegació principal" class="fixed inset-x-0 bottom-0 z-30 border-t border-cream-200 bg-white pb-[env(safe-area-inset-bottom)] sm:hidden">
    <div class="grid grid-flow-col auto-cols-fr">
        @foreach($links as $route => [$label, $icon])
            <a
                href="{{ route($route) }}"
                wire:navigate
                @if(request()->routeIs($route)) aria-current="page" @endif
                class="flex min-h-[56px] flex-col items-center justify-center gap-0.5 text-xs font-medium {{ request()->routeIs($route) ? 'text-forest-700' : 'text-bark-700' }}"
            >
                <flux:icon :name="$icon" :variant="request()->routeIs($route) ? 'solid' : 'outline'" />
                {{ $label }}
            </a>
        @endforeach
    </div>
</nav>
