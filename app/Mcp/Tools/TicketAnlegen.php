<?php

namespace App\Mcp\Tools;

use App\Enums\Prioritaet;
use App\Enums\Quelle;
use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\TicketStatus;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Ein Ticket auf Zuruf: "Leg ein Ticket für Ricarda an".
 *
 * Kunde oder Projekt kommen als Name, Kürzel oder Slug. Passt mehr als
 * eines, gibt es die Kandidaten zurück — Sunny fragt nach, statt zu raten.
 * Ist nur der Kunde genannt und hat er genau ein laufendes Projekt, gilt
 * das; sonst ebenfalls Rückfrage.
 *
 * Das Ticket trägt die Quelle "sunny" und als Ersteller den Menschen, für
 * den Sunny handelt. Nach außen meldet das Anlegen nichts: der
 * TicketObserver meldet nur, was von außen kommt, und an den Kunden geht
 * während einer Stellvertretung ohnehin nichts.
 */
#[Name('ticket_anlegen')]
#[Title('Ticket anlegen')]
#[Description('Ein Ticket anlegen. Kunde oder Projekt über Namen, Kürzel oder Slug; bei Mehrdeutigkeit kommen Kandidaten zurück. Der Kunde wird nicht benachrichtigt.')]
class TicketAnlegen extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'titel' => ['required', 'string', 'min:3', 'max:255'],
            'beschreibung' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'kunde' => ['required_without:projekt', 'string', 'max:100'],
            'projekt' => ['sometimes', 'string', 'max:100'],
            'prioritaet' => ['sometimes', 'string', 'in:'.implode(',', array_column(Prioritaet::cases(), 'value'))],
            'faellig_am' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'zugewiesen_an' => ['sometimes', 'nullable', 'string', 'max:100'],
            'seite' => ['sometimes', 'nullable', 'string', 'max:2048'],
        ]);

        $nutzer = $this->nutzer();

        if ($nutzer->cannot('create', Ticket::class)) {
            return $this->fehler('Keine Berechtigung, Tickets anzulegen.');
        }

        $kunde = null;

        if (filled($daten['kunde'] ?? null)) {
            $kunde = Aufloesen::kunde($daten['kunde'], $nutzer);

            if (! $kunde instanceof Customer) {
                return $this->mehrdeutig('Kunde', $daten['kunde'], $kunde);
            }
        }

        if (filled($daten['projekt'] ?? null)) {
            $projekt = Aufloesen::projekt($daten['projekt'], $nutzer, $kunde);

            if (! $projekt instanceof Project) {
                return $this->mehrdeutig('Projekt', $daten['projekt'], $projekt);
            }
        } else {
            $laufende = Project::query()
                ->sichtbarFuer($nutzer)
                ->with('customer')
                ->where('customer_id', $kunde->getKey())
                ->where('status', '!=', 'abgeschlossen')
                ->orderBy('name')
                ->get();

            if ($laufende->count() !== 1) {
                return $laufende->isEmpty()
                    ? $this->fehler("{$kunde->name} hat kein laufendes Projekt. Bitte ein Projekt angeben.")
                    : $this->fehler("{$kunde->name} hat mehrere Projekte. Bitte nachfragen, welches.", [
                        'kandidaten' => Aufloesen::kandidaten($laufende),
                    ]);
            }

            $projekt = $laufende->first();
        }

        $zustaendig = null;

        if (filled($daten['zugewiesen_an'] ?? null)) {
            $zustaendig = Aufloesen::teammitglied($daten['zugewiesen_an'], $nutzer);

            if (! $zustaendig instanceof User) {
                return $this->mehrdeutig('Person', $daten['zugewiesen_an'], $zustaendig);
            }
        }

        $stadium = TicketStatus::standard();

        if ($stadium === null) {
            return $this->fehler('Es ist kein Ticket-Stadium eingerichtet.');
        }

        $ticket = Ticket::create([
            'project_id' => $projekt->id,
            'titel' => trim($daten['titel']),
            'beschreibung' => $daten['beschreibung'] ?? null,
            'ticket_status_id' => $stadium->id,
            'prioritaet' => $daten['prioritaet'] ?? Prioritaet::Normal->value,
            'faellig_am' => $daten['faellig_am'] ?? null,
            'seite' => filled($daten['seite'] ?? null) ? trim($daten['seite']) : null,
            'assigned_to' => $zustaendig?->getKey(),
            'created_by' => $nutzer->getKey(),
            'quelle' => Quelle::Sunny,
        ]);

        return $this->antwort([
            'angelegt' => true,
            'ticket' => Darstellung::ticket($ticket->fresh()),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'titel' => $schema->string()->min(3)->max(255)->required()->description('Kurzer Titel.'),
            'beschreibung' => $schema->string()->max(20000)->description('Was zu tun ist.'),
            'seite' => $schema->string()->max(2048)->description('Die Webseite, um die es geht, z. B. https://beispiel.de oder www.beispiel.de. Gehört hierhin, nicht in die Beschreibung.'),
            'kunde' => $schema->string()->max(100)->description('Name, Kürzel oder Slug des Kunden (oder projekt angeben).'),
            'projekt' => $schema->string()->max(100)->description('Name oder Slug des Projekts (oder kunde angeben).'),
            'prioritaet' => $schema->string()->enum(array_column(Prioritaet::cases(), 'value'))->description('Vorgabe: normal.'),
            'faellig_am' => $schema->string()->format('date')->description('JJJJ-MM-TT.'),
            'zugewiesen_an' => $schema->string()->max(100)->description('Name oder Adresse aus dem Team, oder "ich".'),
        ];
    }
}
