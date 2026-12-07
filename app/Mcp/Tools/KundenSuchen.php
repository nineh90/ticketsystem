<?php

namespace App\Mcp\Tools;

use App\Enums\Betreuung;
use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('kunden_suchen')]
#[Title('Kunden suchen')]
#[Description('Kunden suchen nach Name, Kürzel, Ansprechpartner oder Kontakt. Mit Zahl der offenen Tickets.')]
#[IsReadOnly]
class KundenSuchen extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'text' => ['sometimes', 'string', 'max:100'],
            'betreuung' => ['sometimes', 'string', 'in:'.implode(',', array_column(Betreuung::cases(), 'value'))],
            ...$this->blaetterregeln(),
        ]);

        $abfrage = Customer::query()
            ->sichtbarFuer($this->nutzer())
            ->withCount(['tickets as offene_tickets' => fn (Builder $q) => $q->offen()])
            ->orderBy('name');

        if (filled($daten['text'] ?? null)) {
            $text = trim($daten['text']);

            $abfrage->where(fn (Builder $q) => $q
                ->where('name', 'ilike', Aufloesen::enthaelt($text))
                ->orWhereRaw('lower(kuerzel) = ?', [mb_strtolower($text)])
                ->orWhere('slug', 'ilike', Aufloesen::enthaelt($text))
                ->orWhere('ansprechpartner', 'ilike', Aufloesen::enthaelt($text))
                ->orWhereHas('kontakte', fn (Builder $k) => $k->where('name', 'ilike', Aufloesen::enthaelt($text))));
        }

        if (filled($daten['betreuung'] ?? null)) {
            $abfrage->where('betreuung', $daten['betreuung']);
        }

        return $this->antwort($this->seite($abfrage, $daten, fn (Customer $k) => [
            ...Darstellung::kunde($k),
            'offene_tickets' => (int) $k->offene_tickets,
        ], 'kunden'));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->max(100)->description('Teil des Namens, Kürzel, Ansprechpartner oder Kontaktname.'),
            'betreuung' => $schema->string()->enum(array_column(Betreuung::cases(), 'value'))
                ->description('interessent, aktiv, ruhend oder beendet.'),
            ...$this->blaetterfelder($schema),
        ];
    }
}
