<?php

namespace App\Mcp\Tools;

use App\Enums\ProjektStatus;
use App\Mcp\Aufloesen;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use App\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Wie GET /api/v1/projects: die nicht abgeschlossenen Projekte, mit Slug —
 * dazu wahlweise nur die eines Kunden.
 */
#[Name('projekte_auflisten')]
#[Title('Projekte auflisten')]
#[Description('Nicht abgeschlossene Projekte mit Slug, Kunde und Kürzel. Optional nur die eines Kunden.')]
#[IsReadOnly]
class ProjekteAuflisten extends Werkzeug
{
    protected const GRENZE = 50;

    protected const GRENZE_MAX = 100;

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'kunde' => ['sometimes', 'string', 'max:100'],
            ...$this->blaetterregeln(),
        ]);

        $abfrage = Project::query()
            ->sichtbarFuer($this->nutzer())
            ->with('customer:id,name,kuerzel')
            ->where('status', '!=', ProjektStatus::Abgeschlossen->value)
            ->orderBy('name');

        if (filled($daten['kunde'] ?? null)) {
            $kunde = Aufloesen::kunde($daten['kunde'], $this->nutzer());

            if (! $kunde instanceof Customer) {
                return $this->mehrdeutig('Kunde', $daten['kunde'], $kunde);
            }

            $abfrage->where('customer_id', $kunde->getKey());
        }

        return $this->antwort($this->seite($abfrage, $daten, fn (Project $p) => [
            'id' => $p->id,
            'slug' => $p->slug,
            'name' => $p->name,
            'kunde' => $p->customer?->name,
            'kuerzel' => $p->customer?->kuerzel,
            'status' => $p->status?->value,
        ], 'projekte'));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kunde' => $schema->string()->max(100)->description('Nur Projekte dieses Kunden (Name, Kürzel oder Slug).'),
            ...$this->blaetterfelder($schema),
        ];
    }
}
