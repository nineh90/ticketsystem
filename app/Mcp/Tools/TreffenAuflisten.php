<?php

namespace App\Mcp\Tools;

use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use App\Models\Treffen;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('treffen_auflisten')]
#[Title('Treffen auflisten')]
#[Description('Treffen in einem Zeitraum, Vorgabe: ab heute die nächsten 14 Tage. Optional nur die eines Kunden.')]
#[IsReadOnly]
class TreffenAuflisten extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'von' => ['sometimes', 'date_format:Y-m-d'],
            'bis' => ['sometimes', 'date_format:Y-m-d'],
            'kunde' => ['sometimes', 'string', 'max:100'],
            'abgesagte' => ['sometimes', 'boolean'],
            ...$this->blaetterregeln(),
        ]);

        $von = isset($daten['von']) ? Carbon::parse($daten['von'])->startOfDay() : today();
        $bis = isset($daten['bis']) ? Carbon::parse($daten['bis'])->endOfDay() : today()->addDays(14)->endOfDay();

        if ($bis->lt($von)) {
            return $this->fehler('„bis“ liegt vor „von“.');
        }

        if ($von->diffInDays($bis) > 366) {
            return $this->fehler('Der Zeitraum darf höchstens ein Jahr umfassen.');
        }

        $abfrage = Treffen::query()
            ->sichtbarFuer($this->nutzer())
            ->whereBetween('beginnt_am', [$von, $bis])
            ->when(! ($daten['abgesagte'] ?? false), fn ($q) => $q->nichtAbgesagt())
            ->alsNaechstes();

        if (filled($daten['kunde'] ?? null)) {
            $kunde = Aufloesen::kunde($daten['kunde'], $this->nutzer());

            if (! $kunde instanceof Customer) {
                return $this->mehrdeutig('Kunde', $daten['kunde'], $kunde);
            }

            $abfrage->where('customer_id', $kunde->getKey());
        }

        return $this->antwort([
            'von' => $von->toDateString(),
            'bis' => $bis->toDateString(),
            ...$this->seite($abfrage, $daten, Darstellung::treffen(...), 'treffen'),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'von' => $schema->string()->format('date')->description('Erster Tag, JJJJ-MM-TT (Vorgabe heute).'),
            'bis' => $schema->string()->format('date')->description('Letzter Tag, JJJJ-MM-TT (Vorgabe heute + 14 Tage).'),
            'kunde' => $schema->string()->max(100)->description('Nur Treffen dieses Kunden.'),
            'abgesagte' => $schema->boolean()->description('Abgesagte mitzeigen (Vorgabe false).'),
            ...$this->blaetterfelder($schema),
        ];
    }
}
