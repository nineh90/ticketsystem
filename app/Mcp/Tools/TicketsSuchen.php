<?php

namespace App\Mcp\Tools;

use App\Enums\Prioritaet;
use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\TicketStatus;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('tickets_suchen')]
#[Title('Tickets suchen')]
#[Description('Tickets suchen. Filter: Text, Kunde, Projekt, Status, Priorität, zugewiesen an, offen/erledigt/alle. Wichtigste zuerst.')]
#[IsReadOnly]
class TicketsSuchen extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'text' => ['sometimes', 'string', 'max:200'],
            'kunde' => ['sometimes', 'string', 'max:100'],
            'projekt' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', 'string', 'max:100'],
            'prioritaet' => ['sometimes', 'string', 'in:'.implode(',', array_column(Prioritaet::cases(), 'value'))],
            'zugewiesen_an' => ['sometimes', 'string', 'max:100'],
            'zustand' => ['sometimes', 'string', 'in:offen,erledigt,alle'],
            ...$this->blaetterregeln(),
        ]);

        $nutzer = $this->nutzer();
        $abfrage = Ticket::query()->sichtbarFuer($nutzer)->with(Darstellung::TICKET_BEZUEGE);

        match ($daten['zustand'] ?? 'offen') {
            'offen' => $abfrage->offen(),
            'erledigt' => $abfrage->whereHas('status', fn (Builder $q) => $q->where('ist_abschluss', true)),
            default => null,
        };

        if (filled($daten['text'] ?? null)) {
            $text = trim($daten['text']);
            $treffer = Aufloesen::ticket($text, $nutzer);

            $abfrage->where(fn (Builder $q) => $q
                ->where('titel', 'ilike', Aufloesen::enthaelt($text))
                ->orWhere('beschreibung', 'ilike', Aufloesen::enthaelt($text))
                ->when($treffer !== null, fn (Builder $k) => $k->orWhereKey($treffer->getKey())));
        }

        $kunde = null;

        if (filled($daten['kunde'] ?? null)) {
            $kunde = Aufloesen::kunde($daten['kunde'], $nutzer);

            if (! $kunde instanceof Customer) {
                return $this->mehrdeutig('Kunde', $daten['kunde'], $kunde);
            }

            $abfrage->where('customer_id', $kunde->getKey());
        }

        if (filled($daten['projekt'] ?? null)) {
            $projekt = Aufloesen::projekt($daten['projekt'], $nutzer, $kunde);

            if (! $projekt instanceof Project) {
                return $this->mehrdeutig('Projekt', $daten['projekt'], $projekt);
            }

            $abfrage->where('project_id', $projekt->getKey());
        }

        if (filled($daten['status'] ?? null)) {
            $stadium = Aufloesen::stadium($daten['status']);

            if (! $stadium instanceof TicketStatus) {
                return $this->mehrdeutig('Status', $daten['status'], $stadium);
            }

            $abfrage->where('ticket_status_id', $stadium->getKey());
        }

        if (filled($daten['prioritaet'] ?? null)) {
            $abfrage->where('prioritaet', $daten['prioritaet']);
        }

        if (filled($daten['zugewiesen_an'] ?? null)) {
            if (in_array(mb_strtolower(trim($daten['zugewiesen_an'])), ['niemand', 'keiner', 'keinem'], true)) {
                $abfrage->whereNull('assigned_to');
            } else {
                $person = Aufloesen::teammitglied($daten['zugewiesen_an'], $nutzer);

                if (! $person instanceof User) {
                    return $this->mehrdeutig('Person', $daten['zugewiesen_an'], $person);
                }

                $abfrage->where('assigned_to', $person->getKey());
            }
        }

        Darstellung::nachPrioritaet($abfrage);

        return $this->antwort($this->seite($abfrage, $daten, Darstellung::ticket(...), 'tickets'));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->max(200)->description('Sucht in Titel und Beschreibung; eine Kennung wie LDX-5 findet das Ticket direkt.'),
            'kunde' => $schema->string()->max(100)->description('Name, Kürzel oder Slug des Kunden.'),
            'projekt' => $schema->string()->max(100)->description('Name oder Slug des Projekts.'),
            'status' => $schema->string()->max(100)->description('Name oder Slug des Stadiums, z. B. "Review".'),
            'prioritaet' => $schema->string()->enum(array_column(Prioritaet::cases(), 'value')),
            'zugewiesen_an' => $schema->string()->max(100)->description('Name oder Adresse; "ich" oder "niemand".'),
            'zustand' => $schema->string()->enum(['offen', 'erledigt', 'alle'])->description('Vorgabe: offen.'),
            ...$this->blaetterfelder($schema),
        ];
    }
}
