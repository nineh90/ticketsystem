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
 * Eine Antwort an den Kunden entwerfen (NID-65, Schritt 8).
 *
 * Über MCP landet nie etwas beim Kunden. Der Entwurf ist bis zur Freigabe
 * eine interne Notiz mit "wartet auf Freigabe" (Comment::alsEntwurf). Im
 * Deck steht er rot markiert mit dem Knopf "Freigeben"; erst dort wird er
 * sichtbar, und erst dann wird der Kunde benachrichtigt. Ein Werkzeug zum
 * Freigeben gibt es hier nicht.
 */
#[Name('antwort_entwerfen')]
#[Title('Antwort an den Kunden entwerfen')]
#[Description('Antwort an den Kunden als Entwurf anlegen. Der Kunde sieht nichts, bis Nils den Entwurf im Deck freigibt; Nils bekommt eine Glocke.')]
class AntwortEntwerfen extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'ticket' => ['required', 'string', 'max:300'],
            'text' => ['required', 'string', 'min:3', 'max:10000'],
            // Wie bei ticket_kommentieren: nichts, was nach Sichtbarkeit klingt.
            'intern' => ['prohibited'],
            'kunden_sichtbar' => ['prohibited'],
            'freigeben' => ['prohibited'],
        ]);

        $nutzer = $this->nutzer();
        $ticket = Aufloesen::ticket($daten['ticket'], $nutzer);

        if ($ticket === null) {
            return $this->fehler("Ticket „{$daten['ticket']}“ nicht gefunden.");
        }

        if ($nutzer->cannot('create', Comment::class) || $nutzer->cannot('view', $ticket)) {
            return $this->fehler('Keine Berechtigung, an diesem Ticket zu schreiben.');
        }

        // Kam das Ticket aus einer Mail, wird aus Gmail geantwortet. Ein
        // freigegebener Entwurf hier wäre ein zweiter Absender und ein
        // zweiter Verlauf für denselben Kunden.
        if ($ticket->istAusMail()) {
            return $this->fehler('Dieses Ticket kam per Mail; geantwortet wird im Gmail-Verlauf, nicht über das Deck. Bitte dort einen Entwurf anlegen.', [
                'thread_id' => $ticket->mail_thread_id,
                'gmail_link' => $ticket->gmail_link,
            ]);
        }

        $entwurf = Comment::alsEntwurf([
            'ticket_id' => $ticket->getKey(),
            'user_id' => $nutzer->getKey(),
            'body' => trim($daten['text']),
        ]);

        return $this->antwort([
            'entworfen' => true,
            'wartet_auf_freigabe' => true,
            'kunde_sieht_es' => false,
            'entwurf_id' => $entwurf->getKey(),
            'ticket' => Darstellung::ticket($ticket),
            'hinweis' => 'Der Kunde sieht den Entwurf erst, wenn Nils ihn im Deck freigibt (Link im Ticket). Bis dahin ist er eine interne Notiz.'
                .($ticket->istVonDerWebsite() ? ' Achtung: Website-Anfrage ohne Kundenbereich; beantwortet wird per Mail, nicht über diesen Entwurf.' : ''),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ticket' => $schema->string()->max(300)->required()->description('Kennung wie LDX-5 oder die Adresse im Deck.'),
            'text' => $schema->string()->min(3)->max(10000)->required()->description('Die Antwort an den Kunden, so wie er sie lesen soll.'),
        ];
    }
}
