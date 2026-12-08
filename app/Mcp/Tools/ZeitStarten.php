<?php

namespace App\Mcp\Tools;

use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Mcp\ZeitZiel;
use App\Models\TimeEntry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Die Uhr an einem Ticket starten.
 *
 * Anders als der Knopf im Deck beendet Sunny eine schon laufende Uhr nicht
 * von selbst: im Deck sieht man die Nachfrage, im Chat ginge sie unter. Läuft
 * schon eine, kommt sie als Fehler zurück, und Sunny fragt, ob gestoppt
 * werden soll (NID-65).
 *
 * Das Ticket rutscht wie im Deck auf "In Arbeit" (TimeEntryObserver). Das
 * meldet dem Kunden nichts: "In Arbeit" ist kein Stadium, das nach außen
 * geht, und während Sunny handelt, sperrt Benachrichtigung::zustellen
 * ohnehin jeden Kundenzugang.
 */
#[Name('zeit_starten')]
#[Title('Zeit starten')]
#[Description('Die Uhr an einem Ticket starten. Läuft schon eine Uhr, kommt sie als Fehler zurück, statt gestoppt zu werden.')]
class ZeitStarten extends Werkzeug
{
    use ZeitZiel;

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            ...$this->zielregeln(),
            'notiz' => ['sometimes', 'nullable', 'string', 'max:255'],
            'abrechenbar' => ['sometimes', 'boolean'],
        ]);

        $nutzer = $this->nutzer();

        if ($nutzer->cannot('create', TimeEntry::class)) {
            return $this->fehler('Keine Berechtigung, Zeiten zu erfassen.');
        }

        $laufend = $nutzer->laufendeZeit();

        if ($laufend !== null) {
            return $this->fehler('Es läuft schon eine Uhr. Erst mit zeit_stoppen beenden, wenn das gewollt ist.', [
                'laufend' => Darstellung::zeit($laufend),
            ]);
        }

        $ticket = $this->zielTicket($daten, $nutzer);

        if ($ticket instanceof Response) {
            return $ticket;
        }

        $stadiumVorher = $ticket->ticket_status_id;

        $zeit = TimeEntry::create([
            'ticket_id' => $ticket->getKey(),
            'user_id' => $nutzer->getKey(),
            'gestartet_am' => now(),
            'beschreibung' => filled($daten['notiz'] ?? null) ? trim($daten['notiz']) : null,
            'abrechenbar' => $daten['abrechenbar'] ?? true,
        ]);

        $ticket->refresh();

        return $this->antwort([
            'gestartet' => true,
            'zeit' => Darstellung::zeit($zeit),
            'ticket' => Darstellung::ticket($ticket),
            'status_geaendert' => $ticket->ticket_status_id !== $stadiumVorher,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->zielfelder($schema),
            'notiz' => $schema->string()->max(255)->description('Was gemacht wird (Tätigkeit).'),
            'abrechenbar' => $schema->boolean()->description('Vorgabe true. false für Kulanz oder Einarbeitung.'),
        ];
    }
}
