<?php

namespace App\Mcp\Tools;

use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use App\Models\Wiedervorlage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Eine Wiedervorlage anlegen: an einem Ticket oder direkt am Kunden.
 *
 * Kunden sehen Wiedervorlagen nie; es entsteht keine Meldung, weder nach
 * außen noch nach innen.
 */
#[Name('wiedervorlage_setzen')]
#[Title('Wiedervorlage setzen')]
#[Description('Zu einem Datum nachfassen: Wiedervorlage an einem Ticket oder Kunden anlegen. Nur intern, der Kunde sieht sie nie.')]
class WiedervorlageSetzen extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'ticket' => ['required_without:kunde', 'nullable', 'string', 'max:300'],
            'kunde' => ['required_without:ticket', 'nullable', 'string', 'max:100'],
            'datum' => ['required', 'date_format:Y-m-d'],
            'notiz' => ['required', 'string', 'min:3', 'max:255'],
            'link' => ['sometimes', 'nullable', 'url:http,https', 'max:500'],
        ]);

        $nutzer = $this->nutzer();

        if ($nutzer->cannot('create', Wiedervorlage::class)) {
            return $this->fehler('Keine Berechtigung, Wiedervorlagen anzulegen.');
        }

        $datum = Carbon::createFromFormat('Y-m-d', $daten['datum'], config('app.timezone'))->startOfDay();

        if ($datum->lt(today())) {
            return $this->fehler('Das Datum liegt in der Vergangenheit. Eine Wiedervorlage liegt heute oder später.');
        }

        $ticket = null;
        $kunde = null;

        if (filled($daten['ticket'] ?? null)) {
            $ticket = Aufloesen::ticket($daten['ticket'], $nutzer);

            if ($ticket === null) {
                return $this->fehler("Ticket „{$daten['ticket']}“ nicht gefunden.");
            }

            $kunde = $ticket->customer;
        } else {
            $kunde = Aufloesen::kunde($daten['kunde'], $nutzer);

            if (! $kunde instanceof Customer) {
                return $this->mehrdeutig('Kunde', $daten['kunde'], $kunde);
            }
        }

        $wv = Wiedervorlage::create([
            'customer_id' => $kunde->getKey(),
            'ticket_id' => $ticket?->getKey(),
            'datum' => $datum,
            'notiz' => trim($daten['notiz']),
            'link' => $daten['link'] ?? null,
            'erstellt_von' => $nutzer->getKey(),
        ]);

        return $this->antwort([
            'angelegt' => true,
            'wiedervorlage' => Darstellung::wiedervorlage($wv->fresh()),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ticket' => $schema->string()->max(300)->description('Kennung wie LDX-5 oder die Adresse im Deck. Statt kunde.'),
            'kunde' => $schema->string()->max(100)->description('Name, Kürzel oder Slug. Statt ticket, wenn es kein Ticket gibt.'),
            'datum' => $schema->string()->required()->description('JJJJ-MM-TT, heute oder später.'),
            'notiz' => $schema->string()->min(3)->max(255)->required()->description('Worum es geht, z. B. "AN-269 Förderantrag nachfragen".'),
            'link' => $schema->string()->max(500)->description('Optional, z. B. zum Angebot in sevDesk.'),
        ];
    }
}
