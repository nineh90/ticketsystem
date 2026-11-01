{{-- In der Kopfzeile, damit ein Ticket von jeder Seite aus angelegt werden kann (NID-42). --}}
<x-filament::button
    tag="a"
    :href="\App\Filament\Resources\Tickets\TicketResource::getUrl('create')"
    icon="heroicon-m-plus"
    size="sm"
    labeled-from="sm"
    tooltip="Neues Ticket"
    class="me-2"
>
    Neues Ticket
</x-filament::button>
