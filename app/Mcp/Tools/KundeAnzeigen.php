<?php

namespace App\Mcp\Tools;

use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use App\Models\Kontakt;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\Treffen;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Die Kundenakte für Sunny — ohne den Tresor.
 *
 * Zugangsdaten gibt es über den MCP-Server nicht, auch nicht als Liste der
 * Bezeichnungen. Die Felder hier sind ausdrücklich aufgezählt statt
 * $kunde->toArray(): eine neue Spalte oder Beziehung an Customer landet so
 * nicht von selbst in Sunnys Antworten.
 */
#[Name('kunde_anzeigen')]
#[Title('Kunde anzeigen')]
#[Description('Ein Kunde mit Stammdaten, Kontakten, Projekten, offenen Tickets und Treffen. Zugangsdaten gibt es hier nicht.')]
#[IsReadOnly]
class KundeAnzeigen extends Werkzeug
{
    private const OFFENE_TICKETS = 20;

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'kunde' => ['required', 'string', 'max:100'],
        ]);

        $nutzer = $this->nutzer();
        $kunde = Aufloesen::kunde($daten['kunde'], $nutzer);

        if (! $kunde instanceof Customer) {
            return $this->mehrdeutig('Kunde', $daten['kunde'], $kunde);
        }

        $offen = Ticket::query()->sichtbarFuer($nutzer)->offen()->where('customer_id', $kunde->getKey());

        return $this->antwort([
            'kunde' => [
                ...Darstellung::kunde($kunde),
                'ansprechpartner' => $kunde->ansprechpartner,
                'email' => $kunde->email,
                'telefon' => $kunde->telefon,
                'website' => $kunde->website,
                'anschrift' => $kunde->anschrift(),
                'kunde_seit' => $kunde->kunde_seit?->toDateString(),
                'vertragsart' => $kunde->vertragsart,
                'vertrag_bis' => $kunde->vertrag_bis?->toDateString(),
                'notizen' => $kunde->notizen,
            ],
            'kontakte' => $kunde->kontakte()->aktiv()->inReihenfolge()->get()->map(fn (Kontakt $k) => [
                'name' => $k->name,
                'funktion' => $k->funktion,
                'email' => $k->email,
                'telefon' => $k->telefon,
                'hauptkontakt' => (bool) $k->hauptkontakt,
            ])->all(),
            'projekte' => Project::query()->sichtbarFuer($nutzer)->where('customer_id', $kunde->getKey())
                ->orderBy('name')->get()->map(fn (Project $p) => [
                    'projekt' => $p->name,
                    'slug' => $p->slug,
                    'status' => $p->status?->getLabel(),
                    'phase' => $p->phase?->getLabel(),
                    'live_url' => $p->live_url,
                    'demo_url' => $p->demo_url,
                ])->all(),
            'offene_tickets' => [
                'anzahl' => (clone $offen)->count(),
                'tickets' => Darstellung::nachPrioritaet($offen->with(Darstellung::TICKET_BEZUEGE))
                    ->limit(self::OFFENE_TICKETS)->get()->map(Darstellung::ticket(...))->all(),
            ],
            'treffen' => [
                'bevorstehend' => Treffen::query()->sichtbarFuer($nutzer)->where('customer_id', $kunde->getKey())
                    ->bevorstehend()->alsNaechstes()->limit(10)->get()->map(Darstellung::treffen(...))->all(),
                'zuletzt' => Treffen::query()->sichtbarFuer($nutzer)->where('customer_id', $kunde->getKey())
                    ->where('beginnt_am', '<', now())->latest('beginnt_am')->limit(3)->get()->map(Darstellung::treffen(...))->all(),
            ],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kunde' => $schema->string()->max(100)->required()->description('Name, Kürzel oder Slug des Kunden, oder der Name eines Kontakts.'),
        ];
    }
}
