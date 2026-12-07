<?php

namespace App\Mcp\Tools;

use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Comment;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Eine interne Notiz — nie etwas, das der Kunde liest.
 *
 * ist_intern steht hier fest auf true, und es gibt kein Feld, das daran
 * etwas ändert. Wer "intern": false mitschickt, wird abgewiesen statt
 * stillschweigend übergangen, damit Sunny nicht glaubt, sie hätte dem
 * Kunden geantwortet.
 */
#[Name('ticket_kommentieren')]
#[Title('Ticket kommentieren (intern)')]
#[Description('Eine interne Notiz an ein Ticket schreiben. Immer intern, nie für den Kunden sichtbar.')]
class TicketKommentieren extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'ticket' => ['required', 'string', 'max:300'],
            'text' => ['required', 'string', 'min:1', 'max:10000'],
            'intern' => ['prohibited'],
            'ist_intern' => ['prohibited'],
        ]);

        $nutzer = $this->nutzer();
        $ticket = Aufloesen::ticket($daten['ticket'], $nutzer);

        if ($ticket === null) {
            return $this->fehler("Ticket „{$daten['ticket']}“ nicht gefunden.");
        }

        if ($nutzer->cannot('create', Comment::class) || $nutzer->cannot('view', $ticket)) {
            return $this->fehler('Keine Berechtigung, hier zu schreiben.');
        }

        $kommentar = Comment::create([
            'ticket_id' => $ticket->getKey(),
            'user_id' => $nutzer->getKey(),
            'body' => trim($daten['text']),
            'ist_intern' => true,
        ]);

        return $this->antwort([
            'kommentiert' => true,
            'intern' => $kommentar->ist_intern,
            'von' => $kommentar->autorAnzeige(),
            'ticket' => Darstellung::ticket($ticket),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ticket' => $schema->string()->max(300)->required()->description('Kennung wie LDX-5 oder die Adresse im Deck.'),
            'text' => $schema->string()->min(1)->max(10000)->required()->description('Die Notiz.'),
        ];
    }
}
