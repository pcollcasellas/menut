<!-- Barra de cerca -->
<div class="p-2 border-b border-stone-200" x-data x-init="$nextTick(() => { const input = $el.querySelector('input'); if (input) { input.focus(); input.click(); } })">
    <flux:input
        icon="magnifying-glass"
        wire:model.live.debounce.200ms="searchQuery"
        placeholder="Cerca o escriu..."
        size="sm"
        inputmode="search"
        autofocus
    />
</div>

<div class="py-1 max-h-72 overflow-y-auto">
    @if(trim($searchQuery) !== '')
        @unless($recipes->contains(fn ($recipe) => Str::lower($recipe->name) === Str::lower(trim($searchQuery))))
            <button wire:click="createRecipe" class="w-full text-left px-4 py-3 lg:py-2 text-sm font-medium text-forest-700 hover:bg-forest-50 transition-colors">
                Crear la recepta «{{ trim($searchQuery) }}»
            </button>
        @endunless
        <button wire:click="useFreeText" class="w-full text-left px-4 py-3 lg:py-2 text-sm text-bark-800 hover:bg-cream-100 transition-colors">
            Posar només el text «{{ trim($searchQuery) }}»
        </button>
        <flux:error name="searchQuery" class="px-4" />
        <hr class="border-stone-200">
    @elseif($currentRecipe || $customText)
        <div x-data="{ moving: false }">
            <button type="button" @click="moving = ! moving" :aria-expanded="moving" class="w-full text-left px-4 py-3 lg:py-2 text-sm text-stone-700 hover:bg-stone-100 transition-colors">
                Moure a un altre àpat
            </button>
            <div x-show="moving" x-cloak class="bg-stone-50 py-1">
                @foreach($moveTargets as $target)
                    <button wire:key="move-{{ $target['date'] }}-{{ $target['meal_type'] }}" wire:click="moveTo('{{ $target['date'] }}', '{{ $target['meal_type'] }}')" class="w-full text-left px-6 py-3 lg:py-2 text-sm text-stone-700 hover:bg-stone-100 transition-colors">
                        {{ $target['label'] }}
                        @if($target['current'])
                            <span class="block text-xs text-stone-600">Intercanviar amb {{ $target['current'] }}</span>
                        @endif
                    </button>
                @endforeach
            </div>
            <button wire:click="selectRecipe(null)" class="w-full text-left px-4 py-3 lg:py-2 text-sm text-red-700 hover:bg-red-50 transition-colors">
                {{ $currentRecipe ? 'Treure recepta' : 'Treure' }}
            </button>
        </div>
        <hr class="border-stone-200">
    @endif

    @if($suggestedRecipes->isNotEmpty() && $recipes->count() > $suggestedRecipes->count())
        <p class="px-4 pt-2 pb-1 text-xs font-medium text-stone-600">Suggeriments</p>
        @foreach($suggestedRecipes as $recipe)
            <button wire:key="suggested-{{ $recipe->id }}" wire:click="selectRecipe({{ $recipe->id }})" class="w-full text-left px-4 py-3 lg:py-2 text-sm text-stone-700 hover:bg-stone-100 transition-colors">
                @if($recipe->is_favorite)<span class="text-forest-600" title="Preferida">★</span>@endif
                {{ $recipe->name }}
            </button>
        @endforeach
        <hr class="border-stone-200">
        <p class="px-4 pt-2 pb-1 text-xs font-medium text-stone-600">Totes</p>
    @endif

    @forelse($recipes as $recipe)
        <button wire:key="recipe-{{ $recipe->id }}" wire:click="selectRecipe({{ $recipe->id }})" class="w-full text-left px-4 py-3 lg:py-2 text-sm text-stone-700 hover:bg-stone-100 transition-colors {{ $recipe->id === $selectedRecipeId ? 'bg-emerald-50 text-emerald-700' : '' }}">
            {{ $recipe->name }}
        </button>
    @empty
        <div class="px-4 py-3 text-sm text-stone-600">
            @if(trim($searchQuery) !== '')
                No s'han trobat receptes
            @else
                No hi ha receptes
            @endif
        </div>
    @endforelse
</div>
