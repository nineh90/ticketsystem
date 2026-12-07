<?php

namespace App\Mcp\Tools;

use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Treffen;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Ein Treffen eintragen — als Bleistiftstrich, nie als Einladung.
 *
 * kunden_sichtbar steht fest auf false: solange der Schalter aus ist, geht
 * keine Meldung an den Kunden (TreffenObserver), und die Einladung schaltet
 * Nils selbst im Deck frei. Wer "einladen": true mitschickt, wird
 * abgewiesen statt übergangen.
 */
#[Name('treffen_anlegen')]
#[Title('Treffen anlegen')]
#[Description('Ein Treffen eintragen, mit oder ohne Kunde. Immer ohne Einladung: der Kunde erfährt nichts, freigeschaltet wird im Deck.')]
class TreffenAnlegen extends Werkzeug
{
    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'titel' => ['required', 'string', 'min:3', 'max:255'],
            'beginnt_am' => ['required', 'date_format:Y-m-d H:i'],
            'dauer_minuten' => ['sometimes', 'integer', 'min:5', 'max:600'],
            'kunde' => ['sometimes', 'nullable', 'string', 'max:100'],
            'projekt' => ['sometimes', 'nullable', 'string', 'max:100'],
            'notiz' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'besprechungslink' => ['sometimes', 'nullable', 'url:https', 'max:500'],
            'einladen' => ['prohibited'],
            'kunden_sichtbar' => ['prohibited'],
        ]);

        $nutzer = $this->nutzer();

        if ($nutzer->cannot('create', Treffen::class)) {
            return $this->fehler('Keine Berechtigung, Treffen anzulegen.');
        }

        // Die Zeit gilt in der Zeitzone des Deck (Europe/Berlin).
        $beginn = Carbon::createFromFormat('Y-m-d H:i', $daten['beginnt_am'], config('app.timezone'));

        if ($beginn->isPast()) {
            return $this->fehler('Der Termin liegt in der Vergangenheit.');
        }

        $kunde = null;

        if (filled($daten['kunde'] ?? null)) {
            $kunde = Aufloesen::kunde($daten['kunde'], $nutzer);

            if (! $kunde instanceof Customer) {
                return $this->mehrdeutig('Kunde', $daten['kunde'], $kunde);
            }
        }

        $projekt = null;

        if (filled($daten['projekt'] ?? null)) {
            $projekt = Aufloesen::projekt($daten['projekt'], $nutzer, $kunde);

            if (! $projekt instanceof Project) {
                return $this->mehrdeutig('Projekt', $daten['projekt'], $projekt);
            }

            $kunde ??= $projekt->customer;
        }

        $treffen = Treffen::create([
            'customer_id' => $kunde?->getKey(),
            'project_id' => $projekt?->getKey(),
            'erstellt_von' => $nutzer->getKey(),
            'titel' => trim($daten['titel']),
            'notiz' => $daten['notiz'] ?? null,
            'beginnt_am' => $beginn,
            'dauer_minuten' => $daten['dauer_minuten'] ?? 30,
            'url' => $daten['besprechungslink'] ?? null,
            // Fest. Siehe oben — die Einladung ist Nils' Handgriff.
            'kunden_sichtbar' => false,
        ]);

        return $this->antwort([
            'angelegt' => true,
            'treffen' => Darstellung::treffen($treffen->fresh()),
            'hinweis' => $kunde !== null
                ? 'Der Kunde ist noch nicht eingeladen. Einladen bitte im Deck freischalten.'
                : null,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'titel' => $schema->string()->min(3)->max(255)->required(),
            'beginnt_am' => $schema->string()->required()->description('Beginn in deutscher Zeit, Form "JJJJ-MM-TT HH:MM".'),
            'dauer_minuten' => $schema->integer()->min(5)->max(600)->description('Vorgabe 30.'),
            'kunde' => $schema->string()->max(100)->description('Name, Kürzel oder Slug. Leer = internes Treffen.'),
            'projekt' => $schema->string()->max(100)->description('Name oder Slug des Projekts.'),
            'notiz' => $schema->string()->max(5000),
            'besprechungslink' => $schema->string()->max(500)->description('https-Adresse, etwa ein Google-Meet-Link.'),
        ];
    }
}
