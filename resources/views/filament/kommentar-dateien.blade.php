{{--
    Die Dateien an einem Kommentar (NID-39): Bilder als Vorschau, alles andere
    als Zeile mit Name und Größe. Eingebunden im Ticketverlauf und als Spalte
    im Kundenbereich — dort über $getRecord() wie in ticket-bilder.blade.php.

    Die Adressen zeigen auf die geschützte Route, nicht auf public/.
--}}
@php
    $dateien ??= $getRecord()->anhaenge;
@endphp

@if ($dateien->isNotEmpty())
    <div class="mt-2 flex flex-wrap items-end gap-2">
        @foreach ($dateien as $datei)
            <a
                href="{{ $datei->url() }}"
                target="_blank"
                rel="noopener"
                title="{{ $datei->dateiname }} ({{ $datei->groesseLesbar() }})"
                @class([
                    'overflow-hidden rounded-lg ring-1 ring-gray-950/10 transition hover:ring-primary-500/40 dark:ring-white/10',
                    'block' => $datei->istBild(),
                    'flex items-center gap-1.5 px-2.5 py-1.5 text-xs text-gray-700 dark:text-gray-200' => ! $datei->istBild(),
                ])
            >
                @if ($datei->istBild())
                    <img src="{{ $datei->url() }}" alt="{{ $datei->dateiname }}" loading="lazy" class="h-24 w-auto max-w-[12rem] object-cover">
                @else
                    <x-filament::icon icon="heroicon-m-document-text" class="h-4 w-4 shrink-0 text-gray-400" />
                    <span class="max-w-[16rem] truncate">{{ $datei->dateiname }}</span>
                    <span class="shrink-0 text-gray-500">{{ $datei->groesseLesbar() }}</span>
                @endif
            </a>
        @endforeach
    </div>
@endif
