<?php

namespace App\Mcp\Tools;

use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/** Eine offene Wiedervorlage auf ein neues Datum legen; altes Datum und Grund kommen in den Verlauf. */
#[Name('wiedervorlage_verschieben')]
#[Title('Wiedervorlage verschieben')]
#[Description('Eine offene Wiedervorlage auf ein neues Datum (heute oder später) verschieben, optional mit Grund.')]
class WiedervorlageVerschieben extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'id' => ['required', 'string', 'max:20'],
            'datum' => ['required', 'date_format:Y-m-d'],
            'notiz' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $nutzer = $this->nutzer();
        $wv = Aufloesen::wiedervorlage($daten['id'], $nutzer);

        if ($wv === null) {
            return $this->fehler("Wiedervorlage „{$daten['id']}“ nicht gefunden. Die ID steht in wiedervorlagen_auflisten.");
        }

        if ($nutzer->cannot('update', $wv)) {
            return $this->fehler('Keine Berechtigung für diese Wiedervorlage.');
        }

        if ($wv->istErledigt()) {
            return $this->fehler('Diese Wiedervorlage ist erledigt. Für erneutes Nachfassen eine neue mit wiedervorlage_setzen anlegen.');
        }

        $datum = Carbon::createFromFormat('Y-m-d', $daten['datum'], config('app.timezone'))->startOfDay();

        if ($datum->lt(today())) {
            return $this->fehler('Das neue Datum liegt in der Vergangenheit.');
        }

        $wv->verschieben($datum, $nutzer, $daten['notiz'] ?? null);

        return $this->antwort([
            'verschoben' => true,
            'wiedervorlage' => Darstellung::wiedervorlage($wv->fresh()),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->max(20)->required()->description('ID aus wiedervorlagen_auflisten.'),
            'datum' => $schema->string()->required()->description('Neues Datum, JJJJ-MM-TT, heute oder später.'),
            'notiz' => $schema->string()->max(255)->description('Grund, z. B. "Verein wartet noch auf Bescheid".'),
        ];
    }
}
