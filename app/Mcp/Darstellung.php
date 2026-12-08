<?php

namespace App\Mcp;

use App\Filament\Resources\Customers\CustomerResource;
use App\Models\Customer;
use App\Models\Dokument;
use App\Models\Ticket;
use App\Models\TimeEntry;
use App\Models\Treffen;
use App\Models\Wiedervorlage;
use App\Support\Dauer;
use App\Support\Messe;
use Illuminate\Database\Eloquent\Builder;

/**
 * Wie Tickets, Kunden und Treffen in Sunnys Antworten aussehen.
 *
 * Eine Form für alle Werkzeuge: eine Ticketzeile sieht in der Übersicht
 * genauso aus wie in der Suche. Sunny soll nicht je Werkzeug lernen müssen,
 * wo der Link steht.
 *
 * Daten stehen in Feldern, nie in einem vorformulierten Satz. Was aus einem
 * Ticket oder Kommentar stammt, ist Text von Menschen — auch von Kunden —
 * und geht als Wert zurück, nicht als Teil einer Anweisung an Sunny.
 */
class Darstellung
{
    /** Die Felder, die jede Ticketzeile braucht, für with(). */
    public const TICKET_BEZUEGE = ['customer:id,name,kuerzel', 'project:id,name,slug', 'status:id,name,slug,ist_abschluss,wartet_auf_kunde', 'zustaendig:id,name'];

    /** @return array<string, mixed> */
    public static function ticket(Ticket $ticket): array
    {
        $ticket->loadMissing(self::TICKET_BEZUEGE);

        return [
            'kennung' => $ticket->kennung(),
            'titel' => $ticket->titel,
            'kunde' => $ticket->customer?->name,
            'projekt' => $ticket->project?->name,
            'status' => $ticket->status?->name,
            'offen' => ! ($ticket->status?->ist_abschluss ?? false),
            'prioritaet' => $ticket->prioritaet->value,
            'faellig_am' => $ticket->faellig_am?->toDateString(),
            'zustaendig' => $ticket->zustaendig?->name,
            // Die Seite, um die es geht, wie eingetragen; seite_link nur,
            // wenn das Deck sie auch verlinkt (http/https oder www.).
            'seite' => filled($ticket->seite) ? $ticket->seite : null,
            'seite_link' => $ticket->seitenLink(),
            // Aus einer Kundenmail: in diesem Gmail-Verlauf antworten.
            'thread_id' => $ticket->mail_thread_id,
            'gmail_link' => $ticket->gmail_link,
            'url' => $ticket->oeffentlicheAdresse(),
        ];
    }

    /** @return array<string, mixed> */
    public static function kunde(Customer $kunde): array
    {
        return [
            'kunde' => $kunde->name,
            'kuerzel' => $kunde->kuerzel,
            'slug' => $kunde->slug,
            'betreuung' => $kunde->betreuung?->getLabel(),
            'ort' => $kunde->ort,
            'url' => CustomerResource::getUrl('view', ['record' => $kunde], panel: 'admin'),
        ];
    }

    /**
     * Ein Angebot, nur zum Lesen.
     *
     * beim_kunden_sichtbar sagt nur, ob er es sehen kann; freigeben oder
     * verschicken geht über Sunny nicht.
     *
     * @return array<string, mixed>
     */
    public static function angebot(Dokument $angebot): array
    {
        $angebot->loadMissing(['customer:id,name,slug', 'project:id,name']);

        return [
            'id' => $angebot->id,
            'nummer' => $angebot->nummer,
            'titel' => $angebot->titel,
            'kunde' => $angebot->customer?->name,
            'projekt' => $angebot->project?->name,
            'betrag' => $angebot->betragLesbar(),
            'stand' => $angebot->stand?->value,
            'datum' => $angebot->datum?->toDateString(),
            'gueltig_bis' => $angebot->faellig_am?->toDateString(),
            'abgelaufen' => $angebot->istUeberfaellig(),
            'beim_kunden_sichtbar' => $angebot->kunden_sichtbar,
            'url' => $angebot->customer ? CustomerResource::getUrl('view', ['record' => $angebot->customer], panel: 'admin') : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function treffen(Treffen $treffen): array
    {
        $treffen->loadMissing(['customer:id,name', 'project:id,name', 'crew:id,name']);

        return [
            'id' => $treffen->id,
            'titel' => $treffen->titel,
            'beginnt_am' => $treffen->beginnt_am->toIso8601String(),
            'dauer_minuten' => $treffen->dauer_minuten,
            'kunde' => $treffen->customer?->name,
            'projekt' => $treffen->project?->name,
            'intern' => $treffen->istIntern(),
            // Ist der Kunde eingeladen? Über Sunny entsteht nie eine
            // Einladung, die schaltet Nils im Deck frei.
            'eingeladen' => $treffen->kunden_sichtbar,
            'abgesagt' => $treffen->istAbgesagt(),
            'crew' => $treffen->crew->pluck('name')->values()->all(),
            'besprechungslink' => $treffen->url,
            'url' => Messe::urlIntern($treffen),
        ];
    }

    /** @return array<string, mixed> */
    public static function wiedervorlage(Wiedervorlage $wv): array
    {
        $wv->loadMissing(['customer:id,name,kuerzel,slug', 'ticket.customer:id,kuerzel']);

        return [
            'id' => $wv->id,
            'datum' => $wv->datum->toDateString(),
            'status' => $wv->istErledigt() ? 'erledigt' : 'offen',
            'faellig' => $wv->istFaellig(),
            'ueberfaellig_seit_tagen' => $wv->istUeberfaellig() ? (int) $wv->datum->diffInDays(today()) : null,
            'notiz' => $wv->notiz,
            'link' => $wv->link,
            'kunde' => $wv->customer?->name,
            'ticket' => $wv->ticket?->kennung(),
            'erledigt_am' => $wv->erledigt_at?->toDateString(),
            'verlauf' => $wv->verlauf,
            // Ins Deck: zum Ticket, sonst zur Kundenakte. Dort steht sie als
            // Reiter "Wiedervorlagen".
            'url' => $wv->ticket?->oeffentlicheAdresse()
                ?? ($wv->customer ? CustomerResource::getUrl('view', ['record' => $wv->customer], panel: 'admin') : null),
        ];
    }

    /** @return array<string, mixed> */
    public static function zeit(TimeEntry $zeit): array
    {
        $zeit->loadMissing(['user:id,name', 'ticket']);

        return [
            'id' => $zeit->id,
            'ticket' => $zeit->ticket?->kennung(),
            'titel' => $zeit->ticket?->titel,
            'wer' => $zeit->user?->name,
            'gestartet_am' => $zeit->gestartet_am->toIso8601String(),
            'beendet_am' => $zeit->beendet_am?->toIso8601String(),
            'laeuft' => $zeit->laeuft(),
            'minuten' => $zeit->bisherigeMinuten(),
            'dauer' => Dauer::alsStunden($zeit->bisherigeMinuten()),
            'notiz' => $zeit->beschreibung,
            'abrechenbar' => $zeit->abrechenbar,
            'url' => $zeit->ticket?->oeffentlicheAdresse(),
        ];
    }

    /**
     * Wichtigste zuerst: Priorität, dann Fälligkeit (ohne Termin zuletzt),
     * dann was am längsten liegt.
     *
     * @param  Builder<Ticket>  $abfrage
     * @return Builder<Ticket>
     */
    public static function nachPrioritaet(Builder $abfrage): Builder
    {
        return $abfrage
            ->orderByRaw("case prioritaet when 'dringend' then 3 when 'hoch' then 2 when 'normal' then 1 else 0 end desc")
            ->orderByRaw('faellig_am asc nulls last')
            ->orderBy('updated_at')
            ->orderBy('id');
    }
}
