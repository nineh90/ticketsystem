<?php

namespace App\Filament\Formulare;

use Filament\Forms\Components\TextInput;

/**
 * Das Feld "Seite" beim Anlegen eines Tickets (NID-41), intern und im
 * Kundenbereich gleich. Bewusst kein Pflichtfeld und keine URL-Prüfung: nicht
 * jedes Ticket betrifft eine Seite, und "Startseite" soll auch gehen.
 */
class Seitenfeld
{
    public static function machen(): TextInput
    {
        return TextInput::make('seite')
            ->label('Seite')
            ->maxLength(2048)
            ->placeholder('https://www.beispiel.de/kontakt');
    }
}
