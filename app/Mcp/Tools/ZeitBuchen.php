<?php

namespace App\Mcp\Tools;

use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Mcp\ZeitZiel;
use App\Models\TimeEntry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Zeit nachtragen: "gestern zwei Stunden an LDX-5".
 *
 * Entweder eine Dauer oder Von und Bis. Ohne Uhrzeit gilt: heute endet die
 * Buchung jetzt (wie "Zeit buchen" im Deck), an einem früheren Tag beginnt
 * sie um 9 Uhr. Für die Abrechnung zählen die Minuten, der Tag stimmt so
 * oder so.
 *
 * Ein Nachtrag beschreibt Vergangenes und schiebt das Ticket deshalb nicht
 * auf "In Arbeit" (TimeEntryObserver).
 */
#[Name('zeit_buchen')]
#[Title('Zeit buchen')]
#[Description('Zeit an einem Ticket nachtragen: Datum und entweder dauer_minuten oder von und bis, dazu eine Notiz.')]
class ZeitBuchen extends Werkzeug
{
    use ZeitZiel;

    /** Weiter zurück wird nicht nachgetragen: das gehört ins Deck, mit Blick auf die Rechnungen. */
    private const HOECHSTENS_TAGE_ZURUECK = 90;

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            ...$this->zielregeln(),
            'datum' => ['required', 'date_format:Y-m-d'],
            'dauer_minuten' => ['required_without_all:von,bis', 'prohibits:bis', 'integer', 'min:1', 'max:720'],
            'von' => ['required_with:bis', 'date_format:H:i'],
            'bis' => ['required_with:von', 'date_format:H:i'],
            'notiz' => ['required', 'string', 'min:3', 'max:255'],
            'abrechenbar' => ['sometimes', 'boolean'],
        ]);

        $nutzer = $this->nutzer();

        if ($nutzer->cannot('create', TimeEntry::class)) {
            return $this->fehler('Keine Berechtigung, Zeiten zu erfassen.');
        }

        $zone = config('app.timezone');
        $tag = Carbon::createFromFormat('Y-m-d', $daten['datum'], $zone)->startOfDay();

        if ($tag->isFuture()) {
            return $this->fehler('Das Datum liegt in der Zukunft. Nachgetragen wird nur, was schon war.');
        }

        if ($tag->lt(today($zone)->subDays(self::HOECHSTENS_TAGE_ZURUECK))) {
            return $this->fehler('Das Datum liegt mehr als '.self::HOECHSTENS_TAGE_ZURUECK.' Tage zurück. So alte Zeiten bitte im Deck nachtragen.');
        }

        if (isset($daten['von'])) {
            $beginn = $tag->copy()->setTimeFromTimeString($daten['von']);
            $ende = $tag->copy()->setTimeFromTimeString($daten['bis']);

            if ($ende->lte($beginn)) {
                return $this->fehler('bis muss nach von liegen (am selben Tag).');
            }

            $minuten = (int) $beginn->diffInMinutes($ende);
        } else {
            $minuten = (int) $daten['dauer_minuten'];

            if ($tag->isToday()) {
                $ende = now()->startOfMinute();
                $beginn = $ende->copy()->subMinutes($minuten);
            } else {
                $beginn = $tag->copy()->setTime(9, 0);
                $ende = $beginn->copy()->addMinutes($minuten);
            }
        }

        if ($ende->isFuture()) {
            return $this->fehler('Die Buchung endet in der Zukunft. Für laufende Arbeit zeit_starten nehmen.');
        }

        $ticket = $this->zielTicket($daten, $nutzer);

        if ($ticket instanceof Response) {
            return $ticket;
        }

        $zeit = TimeEntry::create([
            'ticket_id' => $ticket->getKey(),
            'user_id' => $nutzer->getKey(),
            'gestartet_am' => $beginn,
            'beendet_am' => $ende,
            'minuten' => $minuten,
            'beschreibung' => trim($daten['notiz']),
            'abrechenbar' => $daten['abrechenbar'] ?? true,
        ]);

        return $this->antwort([
            'gebucht' => true,
            'zeit' => Darstellung::zeit($zeit),
            'ticket' => Darstellung::ticket($ticket),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->zielfelder($schema),
            'datum' => $schema->string()->required()->description('JJJJ-MM-TT, heute oder bis 90 Tage zurück.'),
            'dauer_minuten' => $schema->integer()->min(1)->max(720)->description('Dauer in Minuten. Statt von/bis.'),
            'von' => $schema->string()->description('HH:MM, deutsche Zeit. Nur zusammen mit bis.'),
            'bis' => $schema->string()->description('HH:MM, deutsche Zeit, am selben Tag.'),
            'notiz' => $schema->string()->min(3)->max(255)->required()->description('Was gemacht wurde (Tätigkeit).'),
            'abrechenbar' => $schema->boolean()->description('Vorgabe true. false für Kulanz oder Einarbeitung.'),
        ];
    }
}
