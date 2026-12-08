<?php

namespace App\Filament\Formulare;

use App\Models\Customer;
use App\Models\Ticket;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * Die Felder einer Wiedervorlage — für die Liste, die Kundenakte und das
 * Ticket.
 *
 * In der Liste werden Kunde und (optional) Ticket gewählt, an der
 * Kundenakte nur noch das Ticket, am Ticket keins von beiden.
 */
class Wiedervorlageformular
{
    /** @return array<int, mixed> */
    public static function felder(bool $mitKundenwahl, bool $mitTicketwahl, ?int $customerId = null): array
    {
        return array_values(array_filter([
            DatePicker::make('datum')
                ->label('Nachfassen am')
                ->required()
                ->native(false)
                ->displayFormat('d.m.Y')
                ->default(today()->addWeek()),

            $mitKundenwahl ? Select::make('customer_id')
                ->label('Kunde')
                ->options(fn () => Customer::query()
                    ->sichtbarFuer(auth()->user())
                    ->orderBy('name')
                    ->pluck('name', 'id'))
                ->searchable()
                ->required()
                ->live()
                ->afterStateUpdated(fn (Set $set) => $set('ticket_id', null)) : null,

            $mitTicketwahl ? Select::make('ticket_id')
                ->label('Ticket')
                ->placeholder('Kein Ticket — direkt am Kunden')
                ->options(fn (Get $get) => self::tickets($customerId ?? $get('customer_id')))
                ->searchable() : null,

            TextInput::make('notiz')
                ->label('Worum geht es?')
                ->required()
                ->maxLength(255)
                ->placeholder('AN-269 Förderantrag nachfragen')
                ->columnSpanFull(),

            TextInput::make('link')
                ->label('Link')
                ->url()
                ->maxLength(500)
                ->placeholder('https://my.sevdesk.de/…')
                ->helperText('Optional, etwa zum Angebot in sevDesk.')
                ->columnSpanFull(),
        ]));
    }

    /** @return array<int, string> */
    private static function tickets(mixed $customerId): array
    {
        if (blank($customerId)) {
            return [];
        }

        return Ticket::query()
            ->sichtbarFuer(auth()->user())
            ->where('customer_id', $customerId)
            ->with('customer:id,kuerzel')
            ->orderByDesc('nummer')
            ->limit(300)
            ->get()
            ->mapWithKeys(fn (Ticket $t) => [$t->getKey() => $t->kennung().' — '.$t->titel])
            ->all();
    }
}
