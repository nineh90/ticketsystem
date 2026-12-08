<?php

namespace App\Mcp\Tools;

use App\Enums\Prioritaet;
use App\Enums\Quelle;
use App\Enums\Rolle;
use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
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
 * Status, Priorität, Fälligkeit, Zuweisung, Titel, Beschreibung und Seite.
 *
 * Titel und Beschreibung kamen mit NID-65 dazu. Bis dahin blieben sie außen
 * vor, weil der Kunde sie mitliest, wenn er das Ticket sieht. Deshalb drei
 * Vorkehrungen:
 *
 *  - Sieht der Kunde das Ticket gerade im Kundenbereich, sagt die Antwort
 *    das (kunde_sieht_es + hinweis). Benachrichtigt wird er nicht.
 *  - Hat der Kunde das Ticket selbst gemeldet, ist die Beschreibung seine
 *    eigene Schilderung. Die ersetzt Sunny nicht, sie kann nur etwas
 *    anhängen. Den Titel darf sie schärfen.
 *  - Die Beschreibung steht nicht im Verlauf (nur der Titel). Damit beim
 *    Ersetzen nichts verloren geht, kommt der alte Text in der Antwort
 *    zurück (vorher).
 *
 * Die Seite (NID-70) sieht der Kunde ebenfalls. Bei Kundentickets darf
 * Sunny sie nur ergänzen, solange sie leer ist; was der Kunde selbst
 * angegeben hat, überschreibt oder entfernt sie nicht.
 *
 * Ein Wechsel nach "Warten auf Kunde" oder in ein abschließendes Stadium
 * löst im TicketObserver eine Meldung an den Kunden aus. Während Sunny
 * handelt, filtert Benachrichtigung::zustellen alle Kundenzugänge heraus —
 * der Kunde erfährt es also nicht. Das steht in der Antwort, damit Nils
 * weiß, dass er sich selbst melden muss.
 */
#[Name('ticket_aendern')]
#[Title('Ticket ändern')]
#[Description('Status, Priorität, Fälligkeit, Zuweisung, Titel, Beschreibung oder Seite (Webseite) eines Tickets ändern. Der Kunde wird nicht benachrichtigt.')]
class TicketAendern extends Werkzeug
{
    /** Was sich ändern lässt; mindestens eines muss kommen. */
    private const FELDER = ['status', 'prioritaet', 'faellig_am', 'zugewiesen_an', 'titel', 'beschreibung', 'seite'];

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'ticket' => ['required', 'string', 'max:300'],
            'status' => ['sometimes', 'string', 'max:100'],
            'prioritaet' => ['sometimes', 'string', 'in:'.implode(',', array_column(Prioritaet::cases(), 'value'))],
            'faellig_am' => ['sometimes', 'string', 'regex:/^(\d{4}-\d{2}-\d{2}|keine)$/'],
            'zugewiesen_an' => ['sometimes', 'string', 'max:100'],
            'titel' => ['sometimes', 'string', 'min:3', 'max:255'],
            'beschreibung' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'beschreibung_modus' => ['sometimes', 'string', 'in:ersetzen,anhaengen'],
            'seite' => ['sometimes', 'nullable', 'string', 'max:2048'],
        ]);

        if (! array_intersect_key($daten, array_flip(self::FELDER))) {
            return $this->fehler('Nichts zu ändern: bitte mindestens eines angeben: '.implode(', ', self::FELDER).'.');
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

        $vorher = [];

        if (isset($daten['titel'])) {
            $vorher['titel'] = $ticket->titel;
            $aenderungen['titel'] = trim($daten['titel']);
        }

        if (array_key_exists('beschreibung', $daten)) {
            $neu = trim((string) $daten['beschreibung']);
            $anhaengen = ($daten['beschreibung_modus'] ?? 'ersetzen') === 'anhaengen';

            if (! $anhaengen && $ticket->quelle === Quelle::Kunde) {
                return $this->fehler('Dieses Ticket hat der Kunde selbst gemeldet; die Beschreibung ist seine Schilderung und wird nicht ersetzt. Mit beschreibung_modus "anhaengen" lässt sich etwas ergänzen.');
            }

            if ($anhaengen && $neu === '') {
                return $this->fehler('Zum Anhängen bitte einen Text in beschreibung angeben.');
            }

            $vorher['beschreibung'] = $ticket->beschreibung;
            $aenderungen['beschreibung'] = $anhaengen
                ? trim(implode("\n\n", array_filter([$ticket->beschreibung, $neu])))
                : ($neu === '' ? null : $neu);

            if (mb_strlen((string) $aenderungen['beschreibung']) > 20000) {
                return $this->fehler('Die Beschreibung würde zu lang (höchstens 20000 Zeichen).');
            }
        }

        if (array_key_exists('seite', $daten)) {
            $seite = trim((string) $daten['seite']);
            $seite = in_array(mb_strtolower($seite), ['', 'keine'], true) ? null : $seite;

            // Wie bei der Beschreibung: was der Kunde selbst angegeben hat,
            // ersetzt Sunny nicht. Fehlt die Seite, darf sie sie ergänzen.
            if ($ticket->quelle === Quelle::Kunde && filled($ticket->seite) && $seite !== $ticket->seite) {
                return $this->fehler('Dieses Ticket hat der Kunde selbst gemeldet und die Seite selbst angegeben ('.$ticket->seite.'). Sie wird nicht überschrieben oder entfernt; das geht nur im Deck.');
            }

            $vorher['seite'] = $ticket->seite;
            $aenderungen['seite'] = $seite;
        }

        $ticket->update($aenderungen);

        $antwort = [
            'geaendert' => array_keys($ticket->getChanges()) !== [],
            'ticket' => Darstellung::ticket($ticket->fresh()),
        ];

        $textGeaendert = $ticket->wasChanged(['titel', 'beschreibung', 'seite']);

        if ($vorher !== [] && $textGeaendert) {
            $antwort['vorher'] = array_intersect_key($vorher, $ticket->getChanges());
            $antwort['kunde_sieht_es'] = $this->kundeSiehtEs($ticket);
        }

        if ($stadium !== null && ($stadium->wartet_auf_kunde || $stadium->ist_abschluss) && $ticket->wasChanged('ticket_status_id')) {
            $antwort['hinweis'] = 'Der Kunde wurde darüber nicht benachrichtigt. Über Sunny geht nichts an Kunden; Bescheid geben bitte selbst im Deck.';
        }

        if (($antwort['kunde_sieht_es'] ?? false) === true) {
            $antwort['hinweis'] = trim(($antwort['hinweis'] ?? '').' Der Kunde sieht dieses Ticket im Kundenbereich und liest die Änderung an Titel, Beschreibung oder Seite dort mit; benachrichtigt wurde er nicht.');
        }

        return $this->antwort($antwort);
    }

    /**
     * Sähe ein Zugang dieses Kunden das Ticket gerade im Kundenbereich?
     *
     * Über dieselbe Regel wie der Kundenbereich (Ticket::sichtbarFuer), mit
     * einem gedachten Kundenzugang: ob der Kunde schon einen echten Zugang
     * hat, ändert nichts daran, dass er ihn morgen haben kann.
     */
    private function kundeSiehtEs(Ticket $ticket): bool
    {
        $kunde = (new User)->forceFill(['rolle' => Rolle::Kunde, 'customer_id' => $ticket->customer_id]);

        return Ticket::query()->whereKey($ticket->getKey())->sichtbarFuer($kunde)->exists();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ticket' => $schema->string()->max(300)->required()->description('Kennung wie LDX-5 oder die Adresse im Deck.'),
            'status' => $schema->string()->max(100)->description('Name oder Slug des Stadiums, z. B. "In Arbeit", "Review", "Erledigt".'),
            'prioritaet' => $schema->string()->enum(array_column(Prioritaet::cases(), 'value')),
            'faellig_am' => $schema->string()->description('JJJJ-MM-TT, oder "keine" zum Entfernen.'),
            'zugewiesen_an' => $schema->string()->max(100)->description('Name oder Adresse aus dem Team, "ich", oder "niemand".'),
            'titel' => $schema->string()->min(3)->max(255)->description('Neuer Titel.'),
            'beschreibung' => $schema->string()->max(20000)->description('Neue Beschreibung. Leer zum Entfernen (nur beim Ersetzen).'),
            'seite' => $schema->string()->max(2048)->description('Webseite, um die es geht (https://… oder www.…). Leer oder "keine" entfernt sie. Bei Kundentickets nur ergänzen, wenn leer.'),
            'beschreibung_modus' => $schema->string()->enum(['ersetzen', 'anhaengen'])->description('Vorgabe "ersetzen". Bei Tickets, die der Kunde gemeldet hat, geht nur "anhaengen".'),
        ];
    }
}
