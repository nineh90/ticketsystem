<?php

namespace App\Mcp\Tools;

use App\Enums\DokumentArt;
use App\Enums\DokumentStand;
use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use App\Models\Dokument;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Die Angebote aus den Kundenakten, nur lesen.
 *
 * Über MCP wird ein Angebot nie verschickt, freigegeben oder entschieden;
 * dafür gibt es hier schlicht kein Werkzeug.
 */
#[Name('angebote_auflisten')]
#[Title('Angebote auflisten')]
#[Description('Angebote aus den Kundenakten auflisten, nur lesen: Nummer, Kunde, Betrag, Stand, gültig bis. Offene zuerst nach Frist.')]
#[IsReadOnly]
class AngeboteAuflisten extends Werkzeug
{
    private const STAENDE = ['offen', 'angenommen', 'abgelehnt', 'storniert', 'alle'];

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'kunde' => ['sometimes', 'string', 'max:100'],
            'stand' => ['sometimes', 'string', 'in:'.implode(',', self::STAENDE)],
            'text' => ['sometimes', 'string', 'max:100'],
            ...$this->blaetterregeln(),
        ]);

        $nutzer = $this->nutzer();

        $abfrage = Dokument::query()
            ->sichtbarFuer($nutzer)
            ->where('art', DokumentArt::Angebot->value)
            ->with(['customer:id,name,slug', 'project:id,name']);

        if (filled($daten['kunde'] ?? null)) {
            $kunde = Aufloesen::kunde($daten['kunde'], $nutzer);

            if (! $kunde instanceof Customer) {
                return $this->mehrdeutig('Kunde', $daten['kunde'], $kunde);
            }

            $abfrage->where('customer_id', $kunde->getKey());
        }

        $stand = $daten['stand'] ?? 'offen';

        if ($stand !== 'alle') {
            $abfrage->where('stand', DokumentStand::from($stand)->value);
        }

        if (filled($daten['text'] ?? null)) {
            $text = trim($daten['text']);
            $abfrage->where(fn ($q) => $q
                ->where('titel', 'ilike', Aufloesen::enthaelt($text))
                ->orWhere('nummer', 'ilike', Aufloesen::enthaelt($text)));
        }

        // Offene nach Frist (ohne Frist zuletzt), sonst die jüngsten zuerst.
        $abfrage->orderByRaw("stand <> 'offen'")
            ->orderByRaw('faellig_am is null')
            ->orderBy('faellig_am')
            ->orderByDesc('datum')
            ->orderByDesc('id');

        return $this->antwort($this->seite($abfrage, $daten, Darstellung::angebot(...), 'angebote'));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kunde' => $schema->string()->max(100)->description('Name, Kürzel oder Slug des Kunden.'),
            'stand' => $schema->string()->enum(self::STAENDE)->description('Vorgabe: offen.'),
            'text' => $schema->string()->max(100)->description('Teil von Titel oder Nummer, z. B. "AN-269".'),
            ...$this->blaetterfelder($schema),
        ];
    }
}
