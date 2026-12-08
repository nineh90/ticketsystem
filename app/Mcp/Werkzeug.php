<?php

namespace App\Mcp;

use App\Models\User;
use App\Support\Stellvertretung;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * Was alle Werkzeuge des Deck-Servers gemeinsam haben.
 *
 * Drei Dinge, die jedes Werkzeug gleich machen muss und keines vergessen
 * darf:
 *
 *  - **Für wen.** Gelesen und geschrieben wird mit den Rechten des Nutzers
 *    aus der Stellvertretung (nutzer()), über dieselben Scopes und Policies
 *    wie die Oberfläche. Heute ist das Nils' Admin-Zugang; kommt Kevin dazu,
 *    sieht Sunny für ihn nur, was er im Deck auch sieht.
 *  - **Streng prüfen.** Jede Eingabe läuft durch pruefen(), mit deutschen
 *    Meldungen — die liest Sunny und gibt sie weiter. Ein lang/-Verzeichnis
 *    gibt es nicht, deshalb stehen die Sätze hier.
 *  - **Kompakt antworten.** JSON ohne Einrückung; Listen mit grenze und
 *    seite, damit eine Frage nach "allen Tickets" nicht 400 Zeilen in den
 *    Chat kippt.
 */
abstract class Werkzeug extends Tool
{
    /** Vorgabe und Obergrenze für Listen. */
    protected const GRENZE = 20;

    protected const GRENZE_MAX = 50;

    protected function nutzer(): User
    {
        // Ohne Stellvertretung kommt hier nichts an (Middleware\SunnyHandelt).
        // Fehlt sie trotzdem, ist das ein Bauteil zu wenig und kein Grund,
        // mit irgendwelchen Rechten weiterzumachen.
        return Stellvertretung::nutzer() ?? throw new \LogicException('Werkzeug ohne Stellvertretung aufgerufen.');
    }

    /**
     * @param  array<string, mixed>  $regeln
     * @return array<string, mixed>
     */
    protected function pruefen(Request $request, array $regeln): array
    {
        $validator = Validator::make($request->all(), $regeln, self::MELDUNGEN);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }

    /** @param  array<string, mixed>  $daten */
    protected function antwort(array $daten): Response
    {
        return Response::json($daten);
    }

    /**
     * Ein Fehler, den Sunny weitergeben soll — gegebenenfalls mit Kandidaten
     * zur Auswahl.
     *
     * @param  array<string, mixed>  $zusatz
     */
    protected function fehler(string $text, array $zusatz = []): Response
    {
        return $zusatz === []
            ? Response::error($text)
            : Response::error(json_encode(['fehler' => $text, ...$zusatz], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Nicht gefunden, oder mehrere passen — dann mit den Kandidaten, damit
     * Sunny nachfragen kann statt zu raten.
     *
     * @param  Collection<int, Model>  $kandidaten
     */
    protected function mehrdeutig(string $was, string $angabe, Collection $kandidaten): Response
    {
        return $kandidaten->isEmpty()
            ? $this->fehler("{$was} „{$angabe}“ nicht gefunden.")
            : $this->fehler("{$was} „{$angabe}“ ist nicht eindeutig. Bitte nachfragen und genauer angeben.", [
                'kandidaten' => Aufloesen::kandidaten($kandidaten),
            ]);
    }

    /**
     * Eine Seite einer Liste.
     *
     * @param  array<string, mixed>  $daten  geprüfte Eingabe mit grenze/seite
     * @param  callable(mixed): array<string, mixed>  $darstellen
     * @return array<string, mixed>
     */
    protected function seite(Builder $abfrage, array $daten, callable $darstellen, string $schluessel): array
    {
        $grenze = (int) ($daten['grenze'] ?? static::GRENZE);
        $seite = (int) ($daten['seite'] ?? 1);

        $gesamt = (clone $abfrage)->count();

        $eintraege = $abfrage->forPage($seite, $grenze)->get()->map($darstellen)->values()->all();

        return [
            $schluessel => $eintraege,
            'gesamt' => $gesamt,
            'seite' => $seite,
            'grenze' => $grenze,
            'weitere' => $seite * $grenze < $gesamt,
        ];
    }

    /** Die Felder grenze und seite für das Schema. */
    protected function blaetterfelder(JsonSchema $schema): array
    {
        return [
            'grenze' => $schema->integer()->min(1)->max(static::GRENZE_MAX)
                ->description('Höchstens so viele Einträge (1–'.static::GRENZE_MAX.', Vorgabe '.static::GRENZE.').'),
            'seite' => $schema->integer()->min(1)->description('Seite, ab 1 (Vorgabe 1).'),
        ];
    }

    /** @return array<string, array<int, string>> */
    protected function blaetterregeln(): array
    {
        return [
            'grenze' => ['sometimes', 'integer', 'min:1', 'max:'.static::GRENZE_MAX],
            'seite' => ['sometimes', 'integer', 'min:1', 'max:10000'],
        ];
    }

    /** @var array<string, string|array<string, string>> */
    private const MELDUNGEN = [
        'required' => ':attribute fehlt.',
        'required_without' => 'Bitte :attribute oder :values angeben.',
        'required_without_all' => 'Bitte mindestens eines angeben: :values.',
        'required_with' => ':attribute fehlt (gehört zu :values).',
        'prohibits' => ':attribute geht nicht zusammen mit :other.',
        'string' => ':attribute muss Text sein.',
        'integer' => ':attribute muss eine ganze Zahl sein.',
        'boolean' => ':attribute muss true oder false sein.',
        'array' => ':attribute muss eine Liste sein.',
        'min' => [
            'string' => ':attribute ist zu kurz (mindestens :min Zeichen).',
            'numeric' => ':attribute muss mindestens :min sein.',
        ],
        'max' => [
            'string' => ':attribute ist zu lang (höchstens :max Zeichen).',
            'numeric' => ':attribute darf höchstens :max sein.',
        ],
        'in' => ':attribute hat einen unbekannten Wert. Erlaubt: :values.',
        'date_format' => ':attribute muss die Form :format haben.',
        'after_or_equal' => ':attribute muss am oder nach :date liegen.',
        'url' => ':attribute muss eine Adresse mit http:// oder https:// sein.',
        'regex' => ':attribute hat eine ungültige Form.',
        'prohibited' => ':attribute ist über Sunny nicht erlaubt.',
    ];
}
