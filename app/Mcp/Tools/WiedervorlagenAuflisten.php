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
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Wiedervorlagen auflisten. Vorgabe: die offenen bis einschließlich heute
 * plus sieben Tage, überfällige zuerst.
 */
#[Name('wiedervorlagen_auflisten')]
#[Title('Wiedervorlagen auflisten')]
#[Description('Wiedervorlagen mit ID, Datum, Notiz, Kunde, Ticket und Link. Vorgabe: offene bis heute + 7 Tage, überfällige zuerst.')]
#[IsReadOnly]
class WiedervorlagenAuflisten extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'bis' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'kunde' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'string', 'in:offen,erledigt,alle'],
            ...$this->blaetterregeln(),
        ]);

        $nutzer = $this->nutzer();
        $status = $daten['status'] ?? 'offen';

        // Ohne bis: bei offenen eine Woche voraus, bei erledigten und allen
        // ohne Grenze — dort fragt man nach dem, was war.
        $bis = filled($daten['bis'] ?? null)
            ? Carbon::createFromFormat('Y-m-d', $daten['bis'], config('app.timezone'))->startOfDay()
            : ($status === 'offen' ? today()->addDays(7) : null);

        $abfrage = Wiedervorlage::query()->sichtbarFuer($nutzer);

        if (filled($daten['kunde'] ?? null)) {
            $kunde = Aufloesen::kunde($daten['kunde'], $nutzer);

            if (! $kunde instanceof Customer) {
                return $this->mehrdeutig('Kunde', $daten['kunde'], $kunde);
            }

            $abfrage->where('customer_id', $kunde->getKey());
        }

        match ($status) {
            'offen' => $abfrage->offen(),
            'erledigt' => $abfrage->erledigt(),
            default => null,
        };

        if ($bis !== null) {
            $abfrage->whereDate('datum', '<=', $bis);
        }

        $status === 'erledigt'
            ? $abfrage->orderByDesc('erledigt_at')->orderByDesc('id')
            : $abfrage->nachDringlichkeit();

        return $this->antwort([
            'bis' => $bis?->toDateString(),
            'status' => $status,
            ...$this->seite($abfrage, $daten, Darstellung::wiedervorlage(...), 'wiedervorlagen'),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'bis' => $schema->string()->description('JJJJ-MM-TT, einschließlich. Vorgabe bei offenen: heute + 7 Tage; sonst ohne Grenze.'),
            'kunde' => $schema->string()->max(100)->description('Name, Kürzel oder Slug.'),
            'status' => $schema->string()->enum(['offen', 'erledigt', 'alle'])->description('Vorgabe "offen".'),
            ...$this->blaetterfelder($schema),
        ];
    }
}
