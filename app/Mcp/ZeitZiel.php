<?php

namespace App\Mcp;

use App\Models\Project;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;

/**
 * Woran eine Zeit hängt: immer an einem Ticket.
 *
 * So ist das Deck gebaut, und so bleibt es (mit Nils am 08.12.2026
 * entschieden): Abrechnung, Kennzahlen der Kundenakte und "Zeiten je
 * Kunde" rechnen alle über das Ticket zum Kunden. Eine Zeit "am Projekt"
 * stünde in keiner dieser Zahlen.
 *
 * Nennt Sunny nur ein Projekt, kommen dessen offene Tickets als Kandidaten
 * zurück, und sie fragt nach. Auch wenn es nur eines gibt: eine Stunde am
 * falschen Ticket fällt erst bei der Rechnung auf.
 */
trait ZeitZiel
{
    /** Für die Regeln von pruefen(). */
    protected function zielregeln(): array
    {
        return [
            'ticket' => ['required_without:projekt', 'nullable', 'string', 'max:300'],
            'projekt' => ['required_without:ticket', 'nullable', 'string', 'max:100'],
        ];
    }

    /** @param  array<string, mixed>  $daten */
    protected function zielTicket(array $daten, User $nutzer): Ticket|Response
    {
        if (filled($daten['ticket'] ?? null)) {
            return Aufloesen::ticket($daten['ticket'], $nutzer)
                ?? $this->fehler("Ticket „{$daten['ticket']}“ nicht gefunden.");
        }

        $projekt = Aufloesen::projekt($daten['projekt'], $nutzer);

        if (! $projekt instanceof Project) {
            return $this->mehrdeutig('Projekt', $daten['projekt'], $projekt);
        }

        $offene = Darstellung::nachPrioritaet(
            Ticket::query()->sichtbarFuer($nutzer)->offen()->where('project_id', $projekt->getKey())->with(Darstellung::TICKET_BEZUEGE),
        )->limit(15)->get();

        if ($offene->isEmpty()) {
            return $this->fehler("Im Projekt „{$projekt->name}“ ist kein Ticket offen. Zeit hängt im Deck immer an einem Ticket: bitte erst eines anlegen (ticket_anlegen) oder ein erledigtes nennen.");
        }

        return $this->fehler('Zeit hängt im Deck immer an einem Ticket. Bitte nachfragen, welches gemeint ist, und es als ticket angeben.', [
            'kandidaten' => $offene->map(Darstellung::ticket(...))->values()->all(),
        ]);
    }

    /** @return array<string, mixed> */
    protected function zielfelder(JsonSchema $schema): array
    {
        return [
            'ticket' => $schema->string()->max(300)->description('Kennung wie LDX-5 oder die Adresse im Deck. Zeit hängt immer an einem Ticket.'),
            'projekt' => $schema->string()->max(100)->description('Statt ticket: Name oder Slug des Projekts. Dann kommen seine offenen Tickets als Kandidaten zurück, gebucht wird noch nichts.'),
        ];
    }
}
