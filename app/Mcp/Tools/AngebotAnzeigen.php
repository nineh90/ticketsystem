<?php

namespace App\Mcp\Tools;

use App\Enums\DokumentArt;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Dokument;
use App\Models\Wiedervorlage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Ein Angebot mit allem, was das Deck dazu weiß, nur lesen.
 *
 * Die Datei selbst gibt es hier nicht, nur ihren Namen und den Link ins
 * Deck. Verschicken, freigeben oder entscheiden geht über Sunny nicht.
 */
#[Name('angebot_anzeigen')]
#[Title('Angebot anzeigen')]
#[Description('Ein Angebot mit Notiz, Antwort des Kunden, Folgeticket und offenen Wiedervorlagen, nur lesen. Über Sunny wird nie etwas verschickt oder freigegeben.')]
#[IsReadOnly]
class AngebotAnzeigen extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'angebot' => ['required', 'string', 'max:100'],
        ]);

        $angabe = trim($daten['angebot']);

        $treffer = Dokument::query()
            ->sichtbarFuer($this->nutzer())
            ->where('art', DokumentArt::Angebot->value)
            ->where(fn (Builder $q) => ctype_digit($angabe)
                ? $q->whereKey((int) $angabe)->orWhereRaw('lower(nummer) = ?', [mb_strtolower($angabe)])
                : $q->whereRaw('lower(nummer) = ?', [mb_strtolower($angabe)]))
            ->limit(5)
            ->get();

        if ($treffer->count() !== 1) {
            return $treffer->isEmpty()
                ? $this->fehler("Angebot „{$angabe}“ nicht gefunden. Bitte die id oder die Nummer aus angebote_auflisten angeben.")
                : $this->fehler("Angebot „{$angabe}“ ist nicht eindeutig.", ['kandidaten' => $treffer->map(Darstellung::angebot(...))->all()]);
        }

        /** @var Dokument $angebot */
        $angebot = $treffer->first()->load(['beantwortetVon:id,name', 'folgeticket.customer', 'hochgeladenVon:id,name']);

        // Wiedervorlagen, die das Angebot nennen (z. B. "AN-269 nachfragen").
        $wiedervorlagen = filled($angebot->nummer)
            ? Wiedervorlage::query()->sichtbarFuer($this->nutzer())->offen()
                ->where('customer_id', $angebot->customer_id)
                ->where('notiz', 'ilike', '%'.addcslashes($angebot->nummer, '%_\\').'%')
                ->nachDringlichkeit()->limit(10)->get()->map(Darstellung::wiedervorlage(...))->all()
            : [];

        return $this->antwort([
            'angebot' => [
                ...Darstellung::angebot($angebot),
                'notiz' => $angebot->notiz,
                'datei' => $angebot->dateiname,
                'hochgeladen_von' => $angebot->hochgeladenVon?->name,
                'wartet_auf_antwort' => $angebot->wartetAufAntwort(),
                'beantwortet_am' => $angebot->beantwortet_at?->toIso8601String(),
                'beantwortet_von' => $angebot->beantwortetVon?->name,
            ],
            'folgeticket' => $angebot->folgeticket ? Darstellung::ticket($angebot->folgeticket) : null,
            'wiedervorlagen' => $wiedervorlagen,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'angebot' => $schema->string()->max(100)->required()->description('id oder Nummer des Angebots, z. B. "AN-269".'),
        ];
    }
}
