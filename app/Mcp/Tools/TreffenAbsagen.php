<?php

namespace App\Mcp\Tools;

use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Support\Messe;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Absagen statt löschen, wie im Deck (TreffenTable "Absagen").
 *
 * Nur für Treffen, die der Kunde nicht sieht: bei einem freigegebenen
 * meldet der TreffenObserver ihm "Termin abgesagt", und über Sunny geht
 * nichts an Kunden. Die Crew erfährt die Absage weiterhin — das ist eine
 * Meldung nach innen.
 *
 * Der Grund landet in der Notiz, mit Datum: eine eigene Spalte gibt es
 * dafür nicht, und in der Notiz steht er dort, wo man im Deck nachsieht.
 */
#[Name('treffen_absagen')]
#[Title('Treffen absagen')]
#[Description('Ein Treffen absagen (nicht löschen). Nur wenn es nicht für den Kunden freigegeben ist; sonst im Deck.')]
class TreffenAbsagen extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'treffen' => ['required', 'string', 'max:300'],
            'grund' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $nutzer = $this->nutzer();
        $treffen = Aufloesen::treffen($daten['treffen'], $nutzer);

        if ($treffen === null) {
            return $this->fehler("Treffen „{$daten['treffen']}“ nicht gefunden. Bitte die ID aus treffen_auflisten angeben.");
        }

        if ($nutzer->cannot('update', $treffen)) {
            return $this->fehler('Keine Berechtigung, dieses Treffen abzusagen.');
        }

        if ($treffen->istAbgesagt()) {
            return $this->fehler('Das Treffen ist bereits abgesagt.', ['treffen' => Darstellung::treffen($treffen)]);
        }

        if ($treffen->kunden_sichtbar) {
            return $this->fehler(
                'Das Treffen ist für den Kunden freigegeben. Absagen bitte im Deck, der Kunde wird dabei benachrichtigt.',
                ['url' => Messe::urlIntern($treffen)],
            );
        }

        $aenderungen = ['abgesagt_at' => now()];

        if (filled($daten['grund'] ?? null)) {
            $zeile = 'Abgesagt am '.now()->format('d.m.Y').' (Sunny für '.$nutzer->name.'): '.trim($daten['grund']);
            $aenderungen['notiz'] = trim(($treffen->notiz ? $treffen->notiz."\n\n" : '').$zeile);
        }

        $treffen->update($aenderungen);

        return $this->antwort([
            'abgesagt' => true,
            'treffen' => Darstellung::treffen($treffen->fresh()),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'treffen' => $schema->string()->max(300)->required()->description('ID aus treffen_auflisten.'),
            'grund' => $schema->string()->max(1000)->description('Wird mit Datum an die Notiz gehängt.'),
        ];
    }
}
