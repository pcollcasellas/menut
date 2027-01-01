<div class="space-y-6">
    @if($errorMessage)
        <div class="rounded-lg border border-terracotta-200 bg-terracotta-50 px-4 py-3 text-sm text-terracotta-800" role="alert">{{ $errorMessage }}</div>
    @endif
    @if($successMessage)
        <div class="rounded-lg border border-forest-200 bg-forest-50 px-4 py-3 text-sm text-forest-800" role="status">{{ $successMessage }}</div>
    @endif

    @if($this->isProcessing)
        <div wire:poll.3s="checkRequest" class="rounded-lg border border-stone-200 bg-white p-8 text-center" role="status">
            <flux:icon.arrow-path class="mx-auto mb-3 animate-spin text-forest-600" />
            <flux:heading>Llegint el menú…</flux:heading>
            <flux:text class="mt-1">Pot trigar un parell de minuts. Pots sortir d'aquesta pàgina i tornar més tard.</flux:text>
        </div>
    @elseif($editing)
        <form wire:submit="save" class="space-y-4">
            <div>
                <flux:heading size="lg">Revisa el menú</flux:heading>
                <flux:text>Comprova les dates i els plats abans de desar. Escriu un plat per línia.</flux:text>
            </div>

            @foreach($days as $index => $day)
                <div wire:key="day-{{ $index }}-{{ $day['date'] }}" class="rounded-lg border border-stone-200 bg-white p-4">
                    <div class="mb-3 flex flex-wrap items-center gap-3">
                        <span class="text-sm font-semibold capitalize text-stone-800">{{ \Carbon\Carbon::parse($day['date'] ?: now())->translatedFormat('l') }}</span>
                        <input type="date" wire:model.blur="days.{{ $index }}.date" aria-label="Data" class="rounded-lg border border-stone-300 px-3 py-2 text-sm focus:border-forest-500 focus:ring-2 focus:ring-forest-500">
                        <label class="flex items-center gap-2 text-sm text-stone-700">
                            <input type="checkbox" wire:model.live="days.{{ $index }}.is_closed" class="rounded border-stone-300 text-forest-600 focus:ring-forest-500">
                            No hi ha escola
                        </label>
                        <button type="button" wire:click="removeDay({{ $index }})" class="touch-target ml-auto text-sm text-stone-600 hover:text-terracotta-700">Treure</button>
                    </div>
                    <flux:error name="days.{{ $index }}.date" />

                    @if($day['is_closed'])
                        <flux:input wire:model="days.{{ $index }}.note" label="Motiu" placeholder="Festiu" />
                    @else
                        <div class="grid gap-3 sm:grid-cols-2">
                            <flux:textarea wire:model="days.{{ $index }}.dishes" label="Dinar" rows="3" />
                            <flux:input wire:model="days.{{ $index }}.snack" label="Berenar" />
                        </div>
                    @endif
                </div>
            @endforeach

            <div class="flex flex-col justify-end gap-3 sm:flex-row">
                <flux:button type="button" wire:click="cancel" variant="ghost">Descartar</flux:button>
                <flux:button type="submit" variant="primary">Desar el menú</flux:button>
            </div>
        </form>
    @else
        <div
            x-data="{
                uploading: false,
                failed: false,
                async pick(event) {
                    const original = event.target.files[0];
                    event.target.value = '';
                    if (!original) return;
                    this.failed = false;
                    this.uploading = true;
                    const file = await this.shrink(original);
                    $wire.$upload('document', file, () => { this.uploading = false }, () => { this.uploading = false; this.failed = true });
                },
                async shrink(file) {
                    if (!file.type.startsWith('image/')) return file;
                    try {
                        const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
                        const scale = Math.min(1, 2000 / Math.max(bitmap.width, bitmap.height));
                        const canvas = document.createElement('canvas');
                        canvas.width = Math.round(bitmap.width * scale);
                        canvas.height = Math.round(bitmap.height * scale);
                        canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
                        const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.82));
                        return blob ? new File([blob], 'menu.jpg', { type: 'image/jpeg' }) : file;
                    } catch {
                        return file;
                    }
                },
            }"
            class="rounded-lg border border-stone-200 bg-white p-6"
        >
            <flux:heading size="lg">Afegeix el menú del mes</flux:heading>
            <flux:text class="mt-1">Puja una foto o el PDF que envia l'escola. La IA en llegeix els plats i tu els revises abans de desar-los.</flux:text>

            <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center">
                <label class="btn-primary touch-target cursor-pointer focus-within:ring-2 focus-within:ring-forest-500 focus-within:ring-offset-2" :class="uploading && 'pointer-events-none opacity-60'">
                    <span x-text="uploading ? 'Pujant…' : 'Pujar foto o PDF'">Pujar foto o PDF</span>
                    <input type="file" accept="image/*,application/pdf" class="sr-only" @change="pick($event)" :disabled="uploading">
                </label>
                <flux:button type="button" wire:click="editMonth" variant="ghost">
                    {{ $this->savedDays->isEmpty() ? 'Omplir-lo a mà' : 'Editar aquest mes' }}
                </flux:button>
            </div>
            <p x-show="failed" x-cloak class="mt-3 text-sm text-terracotta-700" role="alert">No s'ha pogut pujar el fitxer. Prova amb un de més petit.</p>
            <flux:error name="document" />
            <flux:text size="xs" class="mt-3">El fitxer s'envia a l'API de Claude per llegir-lo i després s'esborra d'aquest servidor.</flux:text>
        </div>

        <div class="rounded-lg border border-stone-200 bg-white">
            <div class="flex items-center justify-between border-b border-stone-200 px-2 py-2">
                <flux:button wire:click="previousMonth" variant="ghost" icon="chevron-left" square aria-label="Mes anterior" />
                <flux:heading class="capitalize">{{ $monthDate->translatedFormat('F Y') }}</flux:heading>
                <flux:button wire:click="nextMonth" variant="ghost" icon="chevron-right" square aria-label="Mes següent" />
            </div>

            @if($this->savedDays->isEmpty())
                <p class="p-8 text-center text-sm text-stone-600">Encara no hi ha el menú d'aquest mes.</p>
            @else
                <ul class="divide-y divide-stone-200">
                    @foreach($this->savedDays as $day)
                        <li wire:key="saved-{{ $day->id }}" class="flex gap-4 px-4 py-3">
                            <div class="w-12 shrink-0 text-center">
                                <div class="text-xs uppercase text-stone-600">{{ $day->date->translatedFormat('D') }}</div>
                                <div class="text-lg font-semibold text-stone-800">{{ $day->date->format('j') }}</div>
                            </div>
                            <x-school-menu-day :day="$day" class="flex-1" />
                        </li>
                    @endforeach
                </ul>
                <div class="border-t border-stone-200 p-3 text-right">
                    <flux:button wire:click="deleteMonth" wire:confirm="Segur que vols esborrar el menú d'aquest mes?" variant="ghost" size="sm" icon="trash">Esborrar el mes</flux:button>
                </div>
            @endif
        </div>
    @endif
</div>
