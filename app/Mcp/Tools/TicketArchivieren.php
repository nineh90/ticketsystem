<?php

namespace App\Mcp\Tools;

use App\Enums\Rolle;
use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Archivieren statt löschen (NID-65, Schritt 7).
 *
 * Das Ticket verschwindet aus allen Listen, bleibt aber mit allem erhalten;
 * zurückholen geht nur im Deck. Kein Statuswechsel, also keine Meldung.
 *
 * Sieht der Kunde das Ticket gerade im Kundenbereich, archiviert Sunny es
 * nicht: es verschwände dort still aus seiner Liste. Das entscheidet Nils
 * im Deck.
 */
#[Name('ticket_archivieren')]
#[Title('Ticket archivieren')]
#[Description('Ticket archivieren statt löschen: weg aus allen Listen, mit Grund, im Deck zurückholbar. Nicht bei Tickets, die der Kunde gerade sieht.')]
class TicketArchivieren extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'ticket' => ['required', 'string', 'max:300'],
            'grund' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $nutzer = $this->nutzer();
        $ticket = Aufloesen::ticket($daten['ticket'], $nutzer);

        if ($ticket === null) {
            $archiviert = $this->archiviertesTicket($daten['ticket'], $nutzer);

            return $archiviert === null
                ? $this->fehler("Ticket „{$daten['ticket']}“ nicht gefunden.")
                : $this->fehler($archiviert->kennung().' ist schon archiviert (Grund: '.$archiviert->archiv_grund.'). Zurückholen geht im Deck.');
        }

        if ($nutzer->cannot('update', $ticket)) {
            return $this->fehler('Keine Berechtigung, dieses Ticket zu archivieren.');
        }

        $kunde = (new User)->forceFill(['rolle' => Rolle::Kunde, 'customer_id' => $ticket->customer_id]);

        if (Ticket::query()->whereKey($ticket->getKey())->sichtbarFuer($kunde)->exists()) {
            return $this->fehler('Der Kunde sieht dieses Ticket gerade im Kundenbereich; dort verschwände es still. Archivieren bitte nur im Deck.', [
                'url' => $ticket->oeffentlicheAdresse(),
            ]);
        }

        $ticket->archivieren($nutzer, $daten['grund']);

        return $this->antwort([
            'archiviert' => true,
            'ticket' => Darstellung::ticket($ticket),
            'grund' => $ticket->archiv_grund,
            'hinweis' => 'Zurückholen geht im Deck: Ticketliste, Filter "Nur archivierte", oder über den Link.',
        ]);
    }

    /** Dieselbe Auflösung, nur im Archiv: für eine verständliche Meldung. */
    private function archiviertesTicket(string $angabe, User $nutzer): ?Ticket
    {
        if (! preg_match('~([a-z0-9]{2,5})-(\d+)~i', $angabe, $teile)) {
            return null;
        }

        return Ticket::query()->nurArchiviert()->sichtbarFuer($nutzer)
            ->whereHas('customer', fn ($q) => $q->whereRaw('lower(kuerzel) = ?', [mb_strtolower($teile[1])]))
            ->where('nummer', (int) $teile[2])
            ->first();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ticket' => $schema->string()->max(300)->required()->description('Kennung wie NID-57 oder die Adresse im Deck.'),
            'grund' => $schema->string()->min(3)->max(500)->required()->description('Warum, z. B. "Lead übernommen als Interessent KEF".'),
        ];
    }
}
