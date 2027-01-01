<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-stone-800 leading-tight">
            Menú de l'escola
        </h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
            @if(auth()->user()->household->school_menu_enabled)
                <livewire:school-menu-manager />
            @else
                <p class="rounded-lg border border-stone-200 bg-white p-8 text-center text-sm text-stone-700">
                    El menú de l'escola està desactivat.
                    <a href="{{ route('profile') }}" wire:navigate class="font-medium text-forest-700 underline">Activa'l a la configuració del menú</a>.
                </p>
            @endif
        </div>
    </div>
</x-app-layout>
