<?php

namespace App\Mcp\Tools;

use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Support\Messe;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Ein Treffen verschieben oder nachbessern — etwa den Meet-Link nachtragen.
 *
 * Die Grenze kommt aus dem TreffenObserver: ist ein Treffen für den Kunden
 * freigegeben, meldet ein neuer Beginn ihm "Neuer Termin". Über Sunny geht
 * aber nichts an Kunden. Bei freigegebenen Treffen sind deshalb nur Titel,
 * Notiz und Besprechungslink erlaubt — die löst der Observer nicht aus.
 * Beginn und Dauer bleiben dann dem Deck vorbehalten: die Dauer meldet zwar
 * nichts, ändert aber still den Termin in seinem Kalender, und genau das
 * soll der Kunde nicht ungefragt erleben.
 *
 * Abgesagte Treffen werden nicht angefasst: wieder ansetzen geht im Deck.
 */
#[Name('treffen_aendern')]
#[Title('Treffen ändern')]
#[Description('Ein Treffen verschieben oder Titel, Notiz, Dauer, Besprechungslink ändern. Ist es für den Kunden freigegeben, nur Titel, Notiz und Link.')]
class TreffenAendern extends Werkzeug
{
    /** Was auch bei freigegebenen Treffen geht: der Observer meldet es niemandem draußen. */
    private const OHNE_KUNDENMELDUNG = ['titel', 'notiz', 'url'];

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'treffen' => ['required', 'string', 'max:300'],
            'titel' => ['sometimes', 'string', 'min:3', 'max:255'],
            'beginnt_am' => ['sometimes', 'date_format:Y-m-d H:i'],
            'dauer_minuten' => ['sometimes', 'integer', 'min:5', 'max:600'],
            'notiz' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'besprechungslink' => ['sometimes', 'nullable', 'url:https', 'max:500'],
            'einladen' => ['prohibited'],
            'kunden_sichtbar' => ['prohibited'],
            'abgesagt' => ['prohibited'],
        ]);

        $nutzer = $this->nutzer();
        $treffen = Aufloesen::treffen($daten['treffen'], $nutzer);

        if ($treffen === null) {
            return $this->fehler("Treffen „{$daten['treffen']}“ nicht gefunden. Bitte die ID aus treffen_auflisten angeben.");
        }

        if ($nutzer->cannot('update', $treffen)) {
            return $this->fehler('Keine Berechtigung, dieses Treffen zu ändern.');
        }

        if ($treffen->istAbgesagt()) {
            return $this->fehler('Das Treffen ist abgesagt. Wieder ansetzen bitte im Deck.', ['url' => Messe::urlIntern($treffen)]);
        }

        $aenderungen = [];

        if (array_key_exists('titel', $daten)) {
            $aenderungen['titel'] = trim($daten['titel']);
        }

        if (array_key_exists('notiz', $daten)) {
            $aenderungen['notiz'] = $daten['notiz'];
        }

        if (array_key_exists('besprechungslink', $daten)) {
            $aenderungen['url'] = $daten['besprechungslink'];
        }

        if (array_key_exists('dauer_minuten', $daten)) {
            $aenderungen['dauer_minuten'] = $daten['dauer_minuten'];
        }

        if (array_key_exists('beginnt_am', $daten)) {
            $beginn = Carbon::createFromFormat('Y-m-d H:i', $daten['beginnt_am'], config('app.timezone'));

            if ($beginn->isPast()) {
                return $this->fehler('Der neue Termin liegt in der Vergangenheit.');
            }

            $aenderungen['beginnt_am'] = $beginn;
        }

        if ($aenderungen === []) {
            return $this->fehler('Nichts zu ändern: bitte titel, beginnt_am, dauer_minuten, notiz oder besprechungslink angeben.');
        }

        if ($treffen->kunden_sichtbar) {
            $verboten = array_diff(array_keys($aenderungen), self::OHNE_KUNDENMELDUNG);

            if ($verboten !== []) {
                return $this->fehler(
                    'Das Treffen ist für den Kunden freigegeben. Verschieben bitte im Deck, der Kunde wird dabei benachrichtigt. Über Sunny gehen hier nur Titel, Notiz und Besprechungslink.',
                    ['url' => Messe::urlIntern($treffen)],
                );
            }
        }

        $treffen->update($aenderungen);

        return $this->antwort([
            'geaendert' => array_keys($treffen->getChanges()) !== [],
            'treffen' => Darstellung::treffen($treffen->fresh()),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'treffen' => $schema->string()->max(300)->required()->description('ID aus treffen_auflisten.'),
            'titel' => $schema->string()->min(3)->max(255),
            'beginnt_am' => $schema->string()->description('Neuer Beginn in deutscher Zeit, "JJJJ-MM-TT HH:MM".'),
            'dauer_minuten' => $schema->integer()->min(5)->max(600),
            'notiz' => $schema->string()->max(5000),
            'besprechungslink' => $schema->string()->max(500)->description('https-Adresse, etwa ein Google-Meet-Link.'),
        ];
    }
}
