{{--
    Fällige Wiedervorlagen auf der Wache (NID-65).

    Das Wurzelelement steht immer da (Livewire bricht sonst ab); ob es die
    Karte überhaupt gibt, entscheidet canView().
--}}
@php
    $eintraege = $this->getWiedervorlagen();
    $anzahl = $this->getAnzahl();
    $liste = \App\Filament\Resources\Wiedervorlagen\WiedervorlageResource::getUrl('index');
@endphp

<x-filament-widgets::widget>
    @if ($eintraege->isNotEmpty())
        <x-filament::section
            icon="heroicon-o-bell-alert"
            heading="Nachfassen"
            :description="$anzahl === 1 ? 'Eine Wiedervorlage ist heute dran oder überfällig.' : $anzahl.' Wiedervorlagen sind heute dran oder überfällig.'"
        >
            <ul class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($eintraege as $wv)
                    <li class="flex flex-wrap items-center gap-x-4 gap-y-1 py-3 first:pt-0 last:pb-0">
                        <div class="w-32 shrink-0">
                            <p @class([
                                'text-sm font-semibold tabular-nums',
                                'text-danger-600 dark:text-danger-400' => $wv->istUeberfaellig(),
                                'text-warning-600 dark:text-warning-400' => ! $wv->istUeberfaellig(),
                            ])>
                                {{ $wv->datum->format('d.m.Y') }}
                            </p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $wv->istUeberfaellig() ? 'überfällig' : 'heute' }}
                            </p>
                        </div>

                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium text-gray-950 dark:text-white">
                                @if (filled($wv->link))
                                    <a href="{{ $wv->link }}" target="_blank" class="hover:underline">{{ $wv->notiz }}</a>
                                @else
                                    {{ $wv->notiz }}
                                @endif
                            </p>
                            <p class="truncate text-xs text-gray-500 dark:text-gray-400">
                                {{ $wv->customer?->name }}@if ($wv->ticket) · {{ $wv->ticket->kennung() }}@endif
                            </p>
                        </div>
                    </li>
                @endforeach
            </ul>

            <div class="mt-3">
                <x-filament::link :href="$liste" size="sm" icon="heroicon-o-arrow-right">
                    Alle Wiedervorlagen
                </x-filament::link>
            </div>
        </x-filament::section>
    @endif
</x-filament-widgets::widget>
