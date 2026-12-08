<?php

namespace App\Mcp\Tools;

use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Die eigene laufende Uhr stoppen, egal an welchem Ticket.
 *
 * Es gibt pro Person höchstens eine, deshalb braucht es keine Angabe,
 * welche. Eine Notiz ergänzt die Tätigkeit: stand beim Start schon eine
 * da, kommt die neue dahinter, statt sie zu überschreiben.
 */
#[Name('zeit_stoppen')]
#[Title('Zeit stoppen')]
#[Description('Die laufende Uhr stoppen und die Dauer festschreiben, optional mit Notiz zur Tätigkeit.')]
class ZeitStoppen extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'notiz' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $laufend = $this->nutzer()->laufendeZeit();

        if ($laufend === null) {
            return $this->fehler('Es läuft gerade keine Uhr.');
        }

        if (filled($daten['notiz'] ?? null)) {
            $laufend->beschreibung = mb_substr(
                implode(' – ', array_filter([$laufend->beschreibung, trim($daten['notiz'])])),
                0,
                255,
            );
        }

        $laufend->stoppen();

        return $this->antwort([
            'gestoppt' => true,
            'zeit' => Darstellung::zeit($laufend->fresh()),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'notiz' => $schema->string()->max(255)->description('Was gemacht wurde. Ergänzt eine Notiz vom Start.'),
        ];
    }
}
