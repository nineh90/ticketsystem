<?php

namespace App\Mcp\Tools;

use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/** Eine Wiedervorlage als erledigt markieren, mit Ergebnis im Verlauf. */
#[Name('wiedervorlage_erledigen')]
#[Title('Wiedervorlage erledigen')]
#[Description('Eine Wiedervorlage als erledigt markieren, optional mit Ergebnis. Sie bleibt in der Historie.')]
class WiedervorlageErledigen extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'id' => ['required', 'string', 'max:20'],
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
            return $this->fehler('Diese Wiedervorlage ist schon erledigt.', ['wiedervorlage' => Darstellung::wiedervorlage($wv)]);
        }

        $wv->erledigen($nutzer, $daten['notiz'] ?? null);

        return $this->antwort([
            'erledigt' => true,
            'wiedervorlage' => Darstellung::wiedervorlage($wv->fresh()),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->max(20)->required()->description('ID aus wiedervorlagen_auflisten.'),
            'notiz' => $schema->string()->max(255)->description('Ergebnis, z. B. "Förderung bewilligt, Auftrag kommt".'),
        ];
    }
}
