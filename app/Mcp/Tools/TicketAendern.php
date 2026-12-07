<?php

namespace App\Mcp\Tools;

use App\Enums\Prioritaet;
use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\TicketStatus;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Status, Priorität, Fälligkeit, Zuweisung — mehr nicht.
 *
 * Titel und Beschreibung bleiben bewusst außen vor: die liest der Kunde
 * mit, wenn er das Ticket gemeldet hat.
 *
 * Ein Wechsel nach "Warten auf Kunde" oder in ein abschließendes Stadium
 * löst im TicketObserver eine Meldung an den Kunden aus. Während Sunny
 * handelt, filtert Benachrichtigung::zustellen alle Kundenzugänge heraus —
 * der Kunde erfährt es also nicht. Das steht in der Antwort, damit Nils
 * weiß, dass er sich selbst melden muss.
 */
#[Name('ticket_aendern')]
#[Title('Ticket ändern')]
#[Description('Status, Priorität, Fälligkeit oder Zuweisung eines Tickets ändern. Der Kunde wird nicht benachrichtigt.')]
class TicketAendern extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'ticket' => ['required', 'string', 'max:300'],
            'status' => ['sometimes', 'string', 'max:100'],
            'prioritaet' => ['sometimes', 'string', 'in:'.implode(',', array_column(Prioritaet::cases(), 'value'))],
            'faellig_am' => ['sometimes', 'string', 'regex:/^(\d{4}-\d{2}-\d{2}|keine)$/'],
            'zugewiesen_an' => ['sometimes', 'string', 'max:100'],
        ]);

        if (! array_intersect_key($daten, array_flip(['status', 'prioritaet', 'faellig_am', 'zugewiesen_an']))) {
            return $this->fehler('Nichts zu ändern: bitte status, prioritaet, faellig_am oder zugewiesen_an angeben.');
        }

        $nutzer = $this->nutzer();
        $ticket = Aufloesen::ticket($daten['ticket'], $nutzer);

        if ($ticket === null) {
            return $this->fehler("Ticket „{$daten['ticket']}“ nicht gefunden.");
        }

        if ($nutzer->cannot('update', $ticket)) {
            return $this->fehler('Keine Berechtigung, dieses Ticket zu ändern.');
        }

        $aenderungen = [];
        $stadium = null;

        if (isset($daten['status'])) {
            $stadium = Aufloesen::stadium($daten['status']);

            if (! $stadium instanceof TicketStatus) {
                return $this->mehrdeutig('Status', $daten['status'], $stadium);
            }

            $aenderungen['ticket_status_id'] = $stadium->getKey();
        }

        if (isset($daten['prioritaet'])) {
            $aenderungen['prioritaet'] = $daten['prioritaet'];
        }

        if (isset($daten['faellig_am'])) {
            $aenderungen['faellig_am'] = $daten['faellig_am'] === 'keine' ? null : $daten['faellig_am'];

            if ($aenderungen['faellig_am'] !== null && ! strtotime($aenderungen['faellig_am'])) {
                return $this->fehler('faellig_am ist kein gültiges Datum.');
            }
        }

        if (isset($daten['zugewiesen_an'])) {
            if (in_array(mb_strtolower(trim($daten['zugewiesen_an'])), ['niemand', 'keiner', 'keinem'], true)) {
                $aenderungen['assigned_to'] = null;
            } else {
                $person = Aufloesen::teammitglied($daten['zugewiesen_an'], $nutzer);

                if (! $person instanceof User) {
                    return $this->mehrdeutig('Person', $daten['zugewiesen_an'], $person);
                }

                $aenderungen['assigned_to'] = $person->getKey();
            }
        }

        $ticket->update($aenderungen);

        $antwort = [
            'geaendert' => array_keys($ticket->getChanges()) !== [],
            'ticket' => Darstellung::ticket($ticket->fresh()),
        ];

        if ($stadium !== null && ($stadium->wartet_auf_kunde || $stadium->ist_abschluss) && $ticket->wasChanged('ticket_status_id')) {
            $antwort['hinweis'] = 'Der Kunde wurde darüber nicht benachrichtigt. Über Sunny geht nichts an Kunden; Bescheid geben bitte selbst im Deck.';
        }

        return $this->antwort($antwort);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ticket' => $schema->string()->max(300)->required()->description('Kennung wie LDX-5 oder die Adresse im Deck.'),
            'status' => $schema->string()->max(100)->description('Name oder Slug des Stadiums, z. B. "In Arbeit", "Review", "Erledigt".'),
            'prioritaet' => $schema->string()->enum(array_column(Prioritaet::cases(), 'value')),
            'faellig_am' => $schema->string()->description('JJJJ-MM-TT, oder "keine" zum Entfernen.'),
            'zugewiesen_an' => $schema->string()->max(100)->description('Name oder Adresse aus dem Team, "ich", oder "niemand".'),
        ];
    }
}
