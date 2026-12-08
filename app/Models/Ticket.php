<?php

namespace App\Models;

use App\Enums\Prioritaet;
use App\Enums\Quelle;
use App\Enums\Rolle;
use App\Enums\TicketArt;
use App\Observers\TicketObserver;
use App\Support\Herkunft;
use App\Support\Stellvertretung;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

#[Fillable([
    'project_id', 'titel', 'beschreibung', 'art', 'ticket_status_id', 'prioritaet',
    'assigned_to', 'created_by', 'faellig_am', 'position', 'quelle', 'external_ref',
    'absender_name', 'absender_email', 'seite',
])]
#[ObservedBy(TicketObserver::class)]
class Ticket extends Model
{
    use HasFactory, LogsActivity;

    /**
     * Wie lange ein offenes Ticket ruhen darf, bevor es auffällt.
     *
     * Stand vorher als Konstante im Widget TeamUeberblick. Seit die Kachel
     * dorthin verlinkt, wo dieselben Tickets stehen, muss die Zahl an einer
     * Stelle stehen: Kachel und Liste, die sich auseinanderentwickeln, sind
     * schlimmer als gar keine Verlinkung — man klickt auf eine 4 und findet
     * sieben Zeilen.
     */
    public const RUHEND_AB_TAGEN = 3;

    /** Wie viel vom Titel in die Adresse darf (siehe getRouteKey). */
    private const TITEL_IN_ADRESSE = 60;

    /**
     * Was im Verlauf protokolliert wird.
     *
     * Bewusst nicht die Beschreibung: sie wird beim Schreiben oft mehrfach
     * überarbeitet und würde den Verlauf mit Textwänden zumüllen, in denen
     * die eigentlich interessanten Ereignisse untergehen — wer hat den
     * Status geändert, wer hat zugewiesen, wann wurde es fällig gestellt.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'titel',
                'ticket_status_id',
                'prioritaet',
                'art',
                'assigned_to',
                'faellig_am',
                // Seit NID-70: Sunny setzt sie, und bei Kundentickets soll
                // nachvollziehbar bleiben, wer sie geändert hat.
                'seite',
                'archiviert_at',
                'archiv_grund',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->useLogName('ticket');
    }

    /**
     * Handelt gerade Sunny, steht das am Verlaufseintrag (properties.quelle).
     *
     * Der Verursacher bleibt der Mensch, für den sie handelt — so zählt die
     * Änderung in allen Auswertungen weiter zu ihm. Die Quelle sorgt nur
     * dafür, dass im Verlauf "Sunny (für Nils)" steht und nicht so getan
     * wird, als hätte Nils selbst geklickt.
     */
    public function beforeActivityLogged(Activity $activity, string $eventName): void
    {
        $quelle = Stellvertretung::quelle();

        if ($quelle !== null) {
            $activity->properties = collect($activity->properties ?? [])->put('quelle', $quelle->value);
        }
    }

    protected $attributes = [
        'prioritaet' => 'normal',
        'art' => 'aufgabe',
        'quelle' => 'manuell',
        'position' => 0,
    ];

    protected function casts(): array
    {
        return [
            'prioritaet' => Prioritaet::class,
            'art' => TicketArt::class,
            'quelle' => Quelle::class,
            'faellig_am' => 'date',
            'erledigt_at' => 'datetime',
            // Wann wir uns selbst daran erinnert haben, dass hier ein Kunde
            // wartet. Setzt allein der Planer (Support\Wache), deshalb nicht
            // in der Fillable-Liste.
            'nachgehakt_at' => 'datetime',
            // Archiv (NID-65): gesetzt nur über archivieren()/zurueckholen().
            'archiviert_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Archivierte Tickets gibt es für den Rest des Systems nicht: keine
        // Liste, kein Brett, keine Zahl, kein Kundenbereich, keine Antwort an
        // Sunny. Wer sie sehen will, sagt es ausdrücklich (mitArchiv(),
        // nurArchiviert()); im Deck ist das der Filter "Archiv" in der
        // Ticketliste und die Ticketseite selbst.
        static::addGlobalScope('archiv', fn (Builder $query) => $query->whereNull($query->qualifyColumn('archiviert_at')));

        static::creating(function (Ticket $ticket) {
            // customer_id wird nie von Hand gesetzt, sondern immer aus dem
            // Projekt abgeleitet. Sonst könnten die beiden Angaben
            // auseinanderlaufen und die Ticketnummer zeigte auf einen anderen
            // Kunden als das Projekt.
            $ticket->customer_id ??= $ticket->project->customer_id;

            $ticket->nummer ??= static::naechsteNummer($ticket->customer_id);
        });

        // Wer neu in eine Spalte kommt, stellt sich hinten an (NID-37).
        //
        // Vorher stand ein neues Ticket mit position 0 ganz oben, und weil
        // man ein Brett von oben nach unten abarbeitet, kam das Neueste
        // zuerst dran — die alten lagen dafür immer länger. Dasselbe beim
        // Wechsel in "Review": wer zuletzt fertig wurde, wurde zuerst
        // geprüft.
        //
        // Nur wenn die Position nicht ausdrücklich mitkommt: das Kanban
        // schreibt nach dem Ablegen die Reihenfolge der ganzen Spalte fest,
        // und die gilt dann.
        static::creating(function (Ticket $ticket) {
            if ($ticket->position === 0 && $ticket->ticket_status_id !== null) {
                $ticket->position = static::naechstePosition($ticket->ticket_status_id);
            }
        });

        static::updating(function (Ticket $ticket) {
            if ($ticket->isDirty('ticket_status_id') && ! $ticket->isDirty('position')) {
                $ticket->position = static::naechstePosition($ticket->ticket_status_id);
            }
        });

        // erledigt_at hängt am Stadium, nicht an einem separaten Feld, das
        // jemand zu setzen vergessen könnte.
        static::saving(function (Ticket $ticket) {
            if (! $ticket->isDirty('ticket_status_id')) {
                return;
            }

            // Bewusst eine eigene Abfrage statt $ticket->status: die
            // Beziehung ist zu diesem Zeitpunkt in der Regel schon geladen
            // und liefert dann noch das ALTE Stadium, während
            // ticket_status_id längst auf das neue zeigt. Das Ergebnis wäre
            // ein erledigt_at, das genau verkehrt herum gesetzt wird.
            $abgeschlossen = (bool) TicketStatus::query()
                ->whereKey($ticket->ticket_status_id)
                ->value('ist_abschluss');

            if ($abgeschlossen && $ticket->erledigt_at === null) {
                $ticket->erledigt_at = now();
            }

            if (! $abgeschlossen) {
                $ticket->erledigt_at = null;
            }
        });
    }

    /** Der Platz hinter der letzten Karte einer Spalte. */
    public static function naechstePosition(int $stadiumId): int
    {
        $letzte = static::query()->where('ticket_status_id', $stadiumId)->max('position');

        return $letzte === null ? 0 : (int) $letzte + 1;
    }

    /**
     * Nächste Ticketnummer für einen Kunden.
     *
     * Der Zähler wird per SELECT ... FOR UPDATE gesperrt, bevor er gelesen und
     * erhöht wird. Ohne die Sperre hätten zwei gleichzeitige Anfragen — etwa
     * zwei von n8n in derselben Sekunde eingelieferte Mails — denselben Wert
     * gelesen und dieselbe Nummer vergeben.
     *
     * Die Sperre gilt nur innerhalb einer Transaktion; deshalb wird hier eine
     * eigene eröffnet, falls noch keine läuft.
     */
    public static function naechsteNummer(int $customerId): int
    {
        $vergeben = function () use ($customerId): int {
            $kunde = DB::table('customers')
                ->where('id', $customerId)
                ->lockForUpdate()
                ->first(['ticket_zaehler']);

            if ($kunde === null) {
                throw new \RuntimeException("Kunde {$customerId} existiert nicht.");
            }

            $naechste = $kunde->ticket_zaehler + 1;

            DB::table('customers')
                ->where('id', $customerId)
                ->update(['ticket_zaehler' => $naechste]);

            return $naechste;
        };

        return DB::transactionLevel() > 0
            ? $vergeben()
            : DB::transaction($vergeben);
    }

    /** Die Nummer, wie sie überall angezeigt wird: LDX-42. */
    /**
     * Die Seite als klickbare Adresse, sonst null (NID-41).
     *
     * Nur http und https: das Feld ist Freitext vom Kunden, und "javascript:…"
     * darf hier nie als Link landen. Bei "www.…" fehlt nur das Protokoll.
     */
    public function seitenLink(): ?string
    {
        $seite = trim((string) $this->seite);

        return match (true) {
            preg_match('~^https?://\S+$~i', $seite) === 1 => $seite,
            preg_match('~^www\.\S+$~i', $seite) === 1 => 'https://'.$seite,
            default => null,
        };
    }

    /**
     * Sähe ein Zugang dieses Kunden das Ticket gerade im Kundenbereich?
     *
     * Über dieselbe Regel wie der Kundenbereich, mit einem gedachten Zugang:
     * ob der Kunde schon einen echten hat, ändert nichts daran, dass er ihn
     * morgen haben kann.
     */
    public function sichtbarFuerKunden(): bool
    {
        $kunde = (new User)->forceFill(['rolle' => Rolle::Kunde, 'customer_id' => $this->customer_id]);

        return static::query()->whereKey($this->getKey())->sichtbarFuer($kunde)->exists();
    }

    /** Aus einer Mail entstanden (POST /api/v1/mails)? Geantwortet wird dann aus Gmail. */
    public function istAusMail(): bool
    {
        return $this->quelle === Quelle::Email || $this->mail_thread_id !== null;
    }

    public function istArchiviert(): bool
    {
        return $this->archiviert_at !== null;
    }

    public function archiviertVon(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archiviert_von');
    }

    /**
     * Ins Archiv: aus allen Listen weg, aber nichts geht verloren.
     *
     * Kein Statuswechsel, also auch keine Meldung, an niemanden. Der Grund
     * steht am Ticket und im Verlauf.
     */
    public function archivieren(User $wer, string $grund): void
    {
        $this->forceFill([
            'archiviert_at' => now(),
            'archiviert_von' => $wer->getKey(),
            'archiv_grund' => trim($grund),
        ])->save();

        // Was in den Glocken noch ungelesen zu diesem Ticket steht, zählt
        // nicht mehr mit: es gibt das Ticket offiziell nicht mehr. Die
        // Meldungen selbst bleiben als Gedächtnis stehen.
        DatabaseNotification::query()
            ->whereNull('read_at')
            ->where('data->herkunft', Herkunft::ticket($this))
            ->update(['read_at' => now()]);
    }

    public function zurueckholen(): void
    {
        $this->forceFill([
            'archiviert_at' => null,
            'archiviert_von' => null,
            'archiv_grund' => null,
        ])->save();
    }

    /** Auch die archivierten. */
    public function scopeMitArchiv(Builder $query): Builder
    {
        return $query->withoutGlobalScope('archiv');
    }

    /** Nur die archivierten. */
    public function scopeNurArchiviert(Builder $query): Builder
    {
        return $query->withoutGlobalScope('archiv')->whereNotNull($query->qualifyColumn('archiviert_at'));
    }

    public function kennung(): string
    {
        return $this->customer->kuerzel.'-'.$this->nummer;
    }

    /**
     * Was in der Adresszeile steht: `dlh-3-allergene-pflegen`.
     *
     * Vorher stand dort die Datenbank-ID — eine Zahl, die in der Oberfläche
     * nirgends vorkommt. Wer einen Link weitergibt oder ein Lesezeichen
     * ansieht, weiß jetzt, worum es geht.
     *
     * Die Kennung steht vorn und der Titel dahinter, und diese Reihenfolge
     * ist die ganze Konstruktion: aufgelöst wird ausschließlich über die
     * Kennung, der Titel ist Beiwerk. Er darf sich ändern, er darf doppelt
     * vorkommen — beides gibt es hier wirklich, "Impressum anpassen" liegt
     * bei zwei Kunden —, ohne dass ein Link darunter kaputtgeht.
     */
    public function getRouteKey(): string
    {
        $kennung = Str::lower($this->customer?->kuerzel.'-'.$this->nummer);

        // Mit 'de', sonst fällt Str::slug die Umlaute einfach weg: aus
        // "Grüße" würde "grusse" statt "gruesse". Auf Deutsch gelesen sieht
        // das nach Tippfehler aus, und Adressen sind das Erste, was man von
        // einem Ticket sieht, bevor man es geöffnet hat.
        $titel = Str::of($this->titel)->slug('-', 'de')->limit(self::TITEL_IN_ADRESSE, '')->trim('-');

        return $titel->isEmpty() ? $kennung : $kennung.'-'.$titel;
    }

    /**
     * Die Adresse, unter der ein Mensch das Ticket im Browser öffnet.
     *
     * Aus APP_URL und nicht über url(): das nähme den Host des Aufrufs, und
     * die Schnittstelle wird intern über das Docker-Netz gerufen. Heraus kam
     * https://ticketsystem/tickets/… — eine Adresse, die außerhalb des
     * Servers nichts öffnet, aber genau dort landet: in einer Mail aus n8n
     * oder an der Anfrage in der Redaktion der Website.
     */
    public function oeffentlicheAdresse(): string
    {
        return rtrim((string) config('app.url'), '/').'/tickets/'.$this->getRouteKey();
    }

    /**
     * Und zurück.
     *
     * Drei Fälle, und der dritte ist der Grund, warum hier überhaupt etwas
     * steht statt einer Slug-Spalte:
     *
     *  - `dlh-3-irgendein-titel` — Kennung vorn, Rest wird weggeworfen.
     *  - `7` — die alte Form. Sie muss gültig bleiben: in den gespeicherten
     *    Benachrichtigungen stehen fertige Adressen mit der ID darin, und
     *    deren "Ansehen"-Knopf soll auch in einem halben Jahr noch etwas
     *    öffnen.
     *  - alles andere — nichts finden, also 404. Ausdrücklich und nicht
     *    dadurch, dass die Abfrage zufällig leer ausgeht.
     *
     * Kürzel sind laut Formular alphanumerisch und zwei bis fünf Zeichen
     * lang, die Nummer ist eine Ziffernfolge — daher lässt sich der Anfang
     * eindeutig abtrennen, ohne dass ein Bindestrich im Titel stört.
     *
     * @param  Builder<Ticket>  $query
     * @return Builder<Ticket>
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        if ($field !== null) {
            return parent::resolveRouteBindingQuery($query, $value, $field);
        }

        $wert = (string) $value;

        if (ctype_digit($wert)) {
            return $query->whereKey($wert);
        }

        if (! preg_match('/^([a-z0-9]{2,5})-(\d+)(?:-|$)/i', $wert, $teile)) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->whereHas('customer', fn (Builder $q) => $q->whereRaw('lower(kuerzel) = ?', [Str::lower($teile[1])]))
            ->where('nummer', (int) $teile[2]);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Der Kunde, der aus dieser Anfrage geworden ist — nicht der, unter dem
     * das Ticket zählt (siehe Support\Anfrage).
     */
    public function interessent(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'interessent_id');
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(TicketStatus::class, 'ticket_status_id');
    }

    public function zustaendig(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function ersteller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /** Fragen im Team, die noch niemand beantwortet hat (NID-36). */
    public function offeneFragen(): HasMany
    {
        return $this->hasMany(Comment::class)->offeneFragen();
    }

    public function wiedervorlagen(): HasMany
    {
        return $this->hasMany(Wiedervorlage::class);
    }

    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    /** Beliebig viele Anhänge je Ticket, vor allem Screenshots. */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class)->latest('id');
    }

    /**
     * Nur die Bilder — für die Vorschau auf der Detailseite.
     *
     * Ohne die Dateien an Kommentaren: die stehen im Gespräch, und diese
     * Vorschau sieht auch der Kunde (NID-39).
     */
    public function bilder(): HasMany
    {
        return $this->attachments()->whereNull('comment_id')->where('mime', 'like', 'image/%');
    }

    /**
     * Der Verlauf.
     *
     * Von Hand definiert statt über das Trait HasActivity: das würde
     * CausesActivity mitbringen, und ein Ticket ist nie Verursacher einer
     * Änderung — nur ihr Gegenstand.
     */
    public function activities(): MorphMany
    {
        return $this->activitiesAsSubject();
    }

    /** Summe der erfassten Minuten. */
    public function erfassteMinuten(): int
    {
        return (int) $this->timeEntries()->sum('minuten');
    }

    /** Nur Tickets, die nicht in einem abschließenden Stadium stehen. */
    public function scopeOffen(Builder $query): Builder
    {
        return $query->whereHas('status', fn (Builder $q) => $q->where('ist_abschluss', false));
    }

    /**
     * Offen und der Termin liegt in der Vergangenheit.
     *
     * Beide Bedingungen gehören zusammen: ein erledigtes Ticket mit altem
     * Termin ist nicht überfällig, sondern fertig.
     *
     * Stand bis eben an vier Stellen ausgeschrieben — im Reiter, in zwei
     * Dashboard-Kacheln und im Filter. Seit die Kacheln auf die Liste
     * verlinken, ist die Doppelung nicht mehr bloß unschön: eine Zahl, die
     * auf eine Liste mit anderer Definition führt, ist eine Lüge.
     */
    public function scopeUeberfaellig(Builder $query): Builder
    {
        return $query
            ->offen()
            ->whereDate('faellig_am', '<', today());
    }

    /**
     * Offen, seit Tagen unverändert und ohne Wortmeldung.
     *
     * Nur auf updated_at zu schauen reicht nicht — ein Ticket, unter dem
     * heute diskutiert wurde, ist nicht liegen geblieben, auch wenn niemand
     * ein Feld angefasst hat.
     */
    public function scopeRuhend(Builder $query): Builder
    {
        $grenze = now()->subDays(self::RUHEND_AB_TAGEN);

        return $query
            ->offen()
            ->where('updated_at', '<', $grenze)
            ->whereDoesntHave('comments', fn (Builder $q) => $q->where('created_at', '>=', $grenze));
    }

    /** Offen und fällig in einem Zeitraum — von heute bis Sonntag etwa. */
    public function scopeFaelligBis(Builder $query, mixed $bis): Builder
    {
        return $query
            ->offen()
            ->whereBetween('faellig_am', [today(), $bis]);
    }

    /** Was Kunden selbst gemeldet haben. */
    public function scopeVomKunden(Builder $query): Builder
    {
        return $query->where('quelle', Quelle::Kunde);
    }

    /**
     * Was von draußen kam: vom Kunden im Kundenbereich oder über die Website.
     *
     * Beiden gemeinsam ist, dass ein Mensch außerhalb auf eine Antwort
     * wartet — anders als bei einem Ticket, das n8n aus einer Mail baut.
     */
    public function scopeVonAussen(Builder $query): Builder
    {
        return $query->whereIn('quelle', [Quelle::Kunde, Quelle::Website]);
    }

    /**
     * Draußen wartet jemand, und wir haben noch nicht geantwortet.
     *
     * Die eine Regel für zwei Stellen: die stündliche Erinnerung
     * (Support\Wache::kundeWartet) und die Zahl "wartet_auf_uns" in der
     * Übersicht für die Website. Stünde sie zweimal da, liefen die beiden
     * auseinander, und dann mahnt der Planer drei Tickets an, während das
     * Dashboard fünf zählt.
     *
     * "Antwort" heißt: ein Kommentar von uns, den der Kunde auch sieht. Eine
     * interne Notiz zählt nicht — der Kunde hat davon nichts, und genau die
     * Verwechslung wäre die teuerste: wir hätten das Gefühl, geantwortet zu
     * haben.
     */
    public function scopeWartetAufUns(Builder $query): Builder
    {
        return $query
            ->offen()
            ->vonAussen()
            ->whereDoesntHave('comments', fn (Builder $q) => $q
                ->where('ist_intern', false)
                ->whereHas('autor', fn (Builder $a) => $a->where('rolle', '!=', Rolle::Kunde->value)));
    }

    /**
     * Tickets, bei denen der Ball beim Kunden liegt.
     *
     * Im Kundenbereich die wichtigste Liste überhaupt: sie beantwortet die
     * einzige Frage, auf die er handeln kann — "muss ich etwas tun?".
     */
    public function scopeWartetAufKunde(Builder $query): Builder
    {
        return $query->whereHas('status', fn (Builder $q) => $q->where('wartet_auf_kunde', true));
    }

    public function wartetAufKunde(): bool
    {
        return (bool) $this->status?->wartet_auf_kunde;
    }

    /** Über die Website hereingekommen — von jemandem, der noch kein Kunde ist. */
    public function istVonDerWebsite(): bool
    {
        return $this->quelle === Quelle::Website;
    }

    /**
     * Kam das Ticket von außen — vom Kunden oder über die Website?
     *
     * Das Gegenstück zu scopeVonAussen für ein einzelnes Ticket: in beiden
     * Fällen wartet draußen jemand, und danach richtet sich, was auf der
     * Brücke hervorgehoben und gemeldet wird.
     */
    public function istVonAussen(): bool
    {
        return $this->istVomKunden() || $this->istVonDerWebsite();
    }

    /** Wurde dieses Ticket von einem Kunden gemeldet? */
    public function istVomKunden(): bool
    {
        return $this->quelle === Quelle::Kunde;
    }

    /**
     * Auf das beschränken, was dieser Nutzer sehen darf.
     *
     * Admins sehen alles. Alle anderen nur Tickets aus Projekten, denen sie
     * zugeordnet sind — das wird hier in der Abfrage erledigt und nicht erst
     * beim Öffnen geprüft, damit fremde Tickets gar nicht erst in Listen,
     * Zählern oder Suchergebnissen auftauchen.
     */
    public function scopeSichtbarFuer(Builder $query, User $nutzer): Builder
    {
        if ($nutzer->istAdmin()) {
            return $query;
        }

        // Der Kunde sieht zwei Dinge, und sonst nichts: was wir von IHM
        // brauchen, und was er selbst gemeldet hat.
        //
        // Bis zum 01.09.2026 sah er alle Tickets seiner freigegebenen
        // Projekte — mit dem Gedanken, er solle sehen, woran gearbeitet wird,
        // ohne zu fragen. Der Gedanke war richtig, das Ergebnis nicht: bei
        // Sarah Schweikert standen 114 Zeilen in der Liste, davon 4, bei
        // denen sie etwas tun konnte. Der Rest war unser Arbeitsbrett in
        // unseren Worten — "Backlog", "Hero überarbeiten", "Notausgang
        // verlegen", drei davon ganz ohne Beschreibung. Eine Liste, in der
        // 110 von 114 Zeilen den Leser nichts angehen, liest niemand; sie
        // versteckt die vier, um die es geht.
        //
        // Bewusst KEIN Freigabehaken je Ticket, obwohl es das Muster im
        // System dreimal gibt (Dokumente, Zugangsdaten, Meilensteine). Ein
        // Haken ist ein Handgriff, den man bei jedem der rund 150 Tickets
        // setzen müsste — und der beim 151. vergessen wird. Diese Regel
        // pflegt sich selbst: sie liest den Stand, den wir ohnehin setzen.
        //
        // Die Kehrseite ist bekannt und in Kauf genommen: fragen wir bei
        // einem Ticket nach, das WIR angelegt haben, und der Kunde antwortet,
        // verschwindet es aus seiner Liste, sobald wir den Stand
        // zurückstellen. Das ist die wörtliche Umsetzung von "nur, was wir
        // von ihm brauchen" — es liegt dann wieder bei uns. Was er selbst
        // gemeldet hat, bleibt dagegen stehen, bis es erledigt ist und
        // darüber hinaus.
        //
        // Die Projektbedingung läuft über die Beziehung und nicht über
        // tickets.customer_id, weil sonst Tickets aus einem verborgenen
        // Projekt durchkämen: sie tragen dieselbe customer_id.
        if ($nutzer->istKunde()) {
            return $query
                ->whereHas(
                    'project',
                    fn (Builder $p) => $p
                        ->where('customer_id', $nutzer->customer_id)
                        ->fuerKundenFreigegeben(),
                )
                // Die Klammer ist Pflicht: ohne sie hinge das orWhere am
                // Ende der gesamten Bedingung und hebelte die Projektprüfung
                // aus — jedes kundengemeldete Ticket wäre für jeden Kunden
                // sichtbar. Das ist genau die Art Leck, die man in einer
                // grünen Testsuite nicht bemerkt.
                ->where(fn (Builder $q) => $q
                    ->wartetAufKunde()
                    ->orWhere('quelle', Quelle::Kunde));
        }

        return $query->where(fn (Builder $q) => $q
            ->whereHas('project.mitarbeiter', fn (Builder $m) => $m->whereKey($nutzer->getKey()))
            ->orWhereHas('customer.mitarbeiter', fn (Builder $m) => $m->whereKey($nutzer->getKey())));
    }
}
