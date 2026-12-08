<?php

namespace App\Support;

use App\Enums\MailEreignis;
use App\Enums\Prioritaet;
use App\Enums\ProjektStatus;
use App\Enums\Quelle;
use App\Enums\Rolle;
use App\Enums\TicketArt;
use App\Models\Comment;
use App\Models\Customer;
use App\Models\Kontakt;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\TicketStatus;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Eine Kundenmail wird ein Ticket — oder ein Eintrag an einem (NID: Wunsch 4).
 *
 * n8n ("Mail – Eingang") hat die Mail schon einsortiert und ruft
 * POST /api/v1/mails auf. Hier steht, was dann passiert:
 *
 *  1. Dieselbe message_id gab es schon (als erste Mail eines Tickets oder als
 *     Folgemail): nichts tun. n8n wiederholt bei jedem Zeitüberschreiten.
 *  2. Der Gmail-Verlauf (thread_id) hat schon ein Ticket: die Mail kommt als
 *     "Mail vom Kunden" ins Gespräch. Ist das Ticket abgeschlossen, geht es
 *     wieder auf; wartete es auf den Kunden, kommt es aus der Wartestellung.
 *     Ist es archiviert, entsteht ein neues Ticket mit Verweis.
 *  3. Sonst ein neues Ticket, beim erkannten Kunden im passenden Projekt,
 *     sonst im Eingang ("anfragen").
 *
 * **Nichts geht an den Kunden.** Die Quelle ist "email": solche Tickets sieht
 * der Kunde erst, wenn Nils sie auf "Warten auf Kunde" setzt (Ticket::
 * scopeSichtbarFuer), und Meldungen über Stadienwechsel gehen bei ihnen nur
 * hinaus, wenn er sie sieht (TicketObserver). Die Mails im Gespräch sind
 * interne Einträge. Geantwortet wird aus Gmail.
 */
class Kundenmail
{
    /**
     * Postfächer für alle: die Domain sagt nichts über die Firma.
     *
     * Lieber eine zu viel als eine zu wenig: eine falsch erkannte Firma legt
     * das Ticket beim falschen Kunden ab, eine nicht erkannte nur im Eingang.
     */
    public const FREEMAILER = [
        'gmail.com', 'googlemail.com', 'web.de', 'gmx.de', 'gmx.net', 'gmx.at', 'gmx.ch', 'gmx.com',
        't-online.de', 'outlook.com', 'outlook.de', 'hotmail.com', 'hotmail.de', 'live.com', 'live.de',
        'msn.com', 'icloud.com', 'me.com', 'mac.com', 'yahoo.com', 'yahoo.de', 'ymail.com', 'aol.com',
        'aol.de', 'freenet.de', 'arcor.de', 'posteo.de', 'posteo.net', 'mailbox.org', 'proton.me',
        'protonmail.com', 'protonmail.ch', 'gmx.org', 'email.de', 'online.de', 'vodafone.de',
        'kabelmail.de', 'mail.de', 'mail.com', 'zoho.com', 'yandex.com', 'yandex.ru', 'mail.ru',
    ];

    /**
     * @param  array<string, mixed>  $daten  geprüfte Eingabe aus dem Controller
     * @return array<string, mixed>
     */
    public static function eingang(array $daten): array
    {
        $messageId = trim($daten['message_id']);

        if (($doppelt = self::schonDa($messageId)) !== null) {
            return self::ergebnis($doppelt, 'doppelt');
        }

        $vorher = Ticket::query()->mitArchiv()
            ->where('mail_thread_id', trim($daten['thread_id']))
            ->latest('id')
            ->first();

        if ($vorher !== null && ! $vorher->istArchiviert()) {
            return self::anhaengen($vorher, $daten);
        }

        return self::neuesTicket($daten, $vorher);
    }

    // ----------------------------------------------------------- Zuordnung

    /**
     * Der Kunde zu einer Absenderadresse, oder null.
     *
     * Zuerst die Adresse selbst: Kontakte, Kundenzugänge (Anmelde- und
     * Benachrichtigungsadresse), Haupt- und Rechnungsadresse. Dann die
     * Domain, außer bei Freemailern, und nur wenn sie zu genau einem Kunden
     * passt.
     */
    public static function kundeZuAdresse(?string $adresse): ?Customer
    {
        $email = Str::lower(trim((string) $adresse));

        if ($email === '' || ! str_contains($email, '@')) {
            return null;
        }

        $eingang = self::eingangKundeId();

        $kontakt = Kontakt::query()
            ->whereRaw('lower(email) = ?', [$email])
            ->when($eingang, fn (Builder $q) => $q->where('customer_id', '!=', $eingang))
            ->orderByDesc('aktiv')
            ->oldest('id')
            ->first();

        if ($kontakt !== null) {
            return $kontakt->customer;
        }

        $zugang = User::query()
            ->where('rolle', Rolle::Kunde->value)
            ->whereNotNull('customer_id')
            ->where(fn (Builder $q) => $q
                ->whereRaw('lower(email) = ?', [$email])
                ->orWhereRaw('lower(benachrichtigungs_email) = ?', [$email]))
            ->oldest('id')
            ->first();

        if ($zugang !== null) {
            return Customer::find($zugang->customer_id);
        }

        $kunde = Customer::query()
            ->where(fn (Builder $q) => $q
                ->whereRaw('lower(email) = ?', [$email])
                ->orWhereRaw('lower(rechnung_email) = ?', [$email]))
            ->when($eingang, fn (Builder $q) => $q->whereKeyNot($eingang))
            ->oldest('id')
            ->first();

        return $kunde ?? self::kundeZuDomain(Str::after($email, '@'));
    }

    public static function istFreemailer(string $domain): bool
    {
        return in_array(Str::lower(trim($domain)), self::FREEMAILER, true);
    }

    private static function kundeZuDomain(string $domain): ?Customer
    {
        $domain = Str::lower(trim($domain));

        if ($domain === '' || self::istFreemailer($domain)) {
            return null;
        }

        $endung = '%@'.addcslashes($domain, '%_\\');
        $eingang = self::eingangKundeId();

        $ids = collect()
            ->merge(Kontakt::query()->whereRaw('lower(email) like ?', [$endung])->pluck('customer_id'))
            ->merge(User::query()->where('rolle', Rolle::Kunde->value)->whereNotNull('customer_id')
                ->whereRaw('lower(email) like ?', [$endung])->pluck('customer_id'))
            ->merge(Customer::query()
                ->where(fn (Builder $q) => $q
                    ->whereRaw('lower(email) like ?', [$endung])
                    ->orWhereRaw('lower(rechnung_email) like ?', [$endung])
                    // Website: https://www.firma.de/…, firma.de, http://firma.de
                    ->orWhereRaw('lower(website) ~ ?', ['^(https?://)?(www\.)?'.preg_quote($domain).'(/|$)']))
                ->pluck('id'))
            ->reject(fn ($id) => $eingang !== null && (int) $id === $eingang)
            ->unique()
            ->values();

        return $ids->count() === 1 ? Customer::find($ids->first()) : null;
    }

    /**
     * Wohin ein neues Ticket gehört.
     *
     * Vorgabe von außen (projekt) zuerst. Leads und Unbekannte in den
     * Eingang. Sonst das einzige aktive Projekt des Kunden; bei mehreren das
     * Projekt namens "Support", wenn es eins gibt, sonst das, in dem zuletzt
     * etwas passiert ist. Ohne aktives Projekt das zuletzt pausierte; ohne
     * jedes Projekt der Eingang.
     */
    public static function projektFuer(?Customer $kunde, ?string $kategorie, ?string $vorgabe = null): ?Project
    {
        if (filled($vorgabe)) {
            $projekt = Project::query()->where('slug', trim($vorgabe))->first();

            if ($projekt !== null) {
                return $projekt;
            }
        }

        if ($kunde === null || $kategorie === 'lead') {
            return self::eingangProjekt();
        }

        foreach ([ProjektStatus::Aktiv, ProjektStatus::Pausiert] as $status) {
            $projekte = $kunde->projects()
                ->where('status', $status->value)
                ->where('slug', '!=', config('ticketsystem.anfragen_projekt'))
                ->get();

            if ($projekte->count() === 1) {
                return $projekte->first();
            }

            if ($projekte->isNotEmpty()) {
                return $projekte->first(fn (Project $p) => in_array(Str::lower($p->slug), ['support', 'wartung'], true)
                        || Str::lower($p->name) === 'support')
                    ?? $projekte->sortByDesc(fn (Project $p) => Ticket::query()->mitArchiv()
                        ->where('project_id', $p->id)->max('updated_at') ?? $p->updated_at)->first();
            }
        }

        return self::eingangProjekt();
    }

    // -------------------------------------------------------------- Wege

    /** @param  array<string, mixed>  $daten */
    private static function anhaengen(Ticket $ticket, array $daten): array
    {
        $von = self::absender($daten);

        try {
            $kommentar = DB::transaction(function () use ($ticket, $daten, $von) {
                $kommentar = new Comment([
                    'ticket_id' => $ticket->getKey(),
                    'user_id' => null,
                    'body' => self::eintragText($daten),
                    'ist_intern' => true,
                ]);
                $kommentar->forceFill([
                    'quelle' => Quelle::Email,
                    'mail_message_id' => trim($daten['message_id']),
                    'mail_von' => $von,
                    'mail_link' => $daten['gmail_link'] ?? null,
                ]);

                if (filled($daten['empfangen_am'] ?? null)) {
                    $kommentar->created_at = Carbon::parse($daten['empfangen_am']);
                }

                $kommentar->save();

                if (filled($daten['gmail_link'] ?? null)) {
                    $ticket->forceFill(['gmail_link' => $daten['gmail_link']])->save();
                }

                return $kommentar;
            });
        } catch (UniqueConstraintViolationException) {
            // Zwei Zustellungen derselben Mail gleichzeitig.
            return self::ergebnis($ticket, 'doppelt');
        }

        $ticket->loadMissing('status');
        $wiederGeoeffnet = false;

        if ($ticket->status?->ist_abschluss) {
            $ziel = ($ticket->assigned_to === null ? TicketStatus::offen() : TicketStatus::inArbeit())
                ?? TicketStatus::standard();

            if ($ziel !== null) {
                $ticket->update(['ticket_status_id' => $ziel->getKey()]);
                $wiederGeoeffnet = true;
            }
        } else {
            // Er hat geantwortet, also warten wir nicht mehr auf ihn.
            Automatik::ausDerWartestellung($ticket);
        }

        $ticket->refresh();

        Benachrichtigung::nachInnen(
            $ticket,
            Notification::make()
                ->title(($wiederGeoeffnet ? $ticket->kennung().' wieder geöffnet: ' : '').'Neue Mail von '.$von)
                ->body($ticket->kennung().' — '.str($daten['zusammenfassung'] ?? $daten['text'])->squish()->limit(160))
                ->icon('heroicon-o-envelope')
                ->color($wiederGeoeffnet ? 'warning' : 'info')
                ->actions([Benachrichtigung::knopf('Ansehen', Benachrichtigung::urlIntern($ticket))]),
            MailEreignis::Antwort,
        );

        return [
            ...self::ergebnis($ticket, 'angehaengt'),
            'wieder_geoeffnet' => $wiederGeoeffnet,
            'eintrag_id' => $kommentar->getKey(),
        ];
    }

    /** @param  array<string, mixed>  $daten */
    private static function neuesTicket(array $daten, ?Ticket $archiviert): array
    {
        $kategorie = filled($daten['kategorie'] ?? null) ? Str::lower(trim($daten['kategorie'])) : null;
        $adresse = $daten['von_email'] ?? $daten['antwort_an'] ?? null;

        $kunde = $kategorie === 'lerndex'
            ? Customer::query()->whereRaw('upper(kuerzel) = ?', ['LDX'])->first()
            : self::kundeZuAdresse($adresse) ?? self::kundeZuAdresse($daten['antwort_an'] ?? null);

        $projekt = self::projektFuer($kunde, $kategorie, $daten['projekt'] ?? null);

        if ($projekt === null) {
            throw new \RuntimeException('Kein Projekt für die Mail: weder ein passendes noch der Eingang "'.config('ticketsystem.anfragen_projekt').'".');
        }

        $stadium = TicketStatus::standard() ?? throw new \RuntimeException('Es ist kein Ticket-Stadium eingerichtet.');

        $beschreibung = self::beschreibung($daten, $archiviert);

        $ticket = new Ticket([
            'project_id' => $projekt->getKey(),
            'titel' => self::titel((string) $daten['betreff']),
            'beschreibung' => $beschreibung,
            'ticket_status_id' => $stadium->getKey(),
            'prioritaet' => $daten['prioritaet'] ?? Prioritaet::Normal->value,
            'faellig_am' => $daten['frist'] ?? null,
            'quelle' => Quelle::Email,
            'external_ref' => trim($daten['message_id']),
            'absender_name' => $daten['von_name'] ?? null,
            'absender_email' => $adresse,
        ]);
        $ticket->art = match ($kategorie === 'lerndex' ? Str::lower((string) ($daten['unterart'] ?? '')) : null) {
            'fehler' => TicketArt::Fehler,
            'feedback' => TicketArt::Aenderung,
            default => TicketArt::Aufgabe,
        };
        $ticket->forceFill([
            'mail_thread_id' => trim($daten['thread_id']),
            'gmail_link' => $daten['gmail_link'] ?? null,
        ]);

        try {
            $ticket->save();
        } catch (UniqueConstraintViolationException) {
            $doppelt = self::schonDa(trim($daten['message_id']));

            if ($doppelt !== null) {
                return self::ergebnis($doppelt, 'doppelt');
            }

            throw new \RuntimeException('Mail konnte nicht angelegt werden.');
        }

        // Im Eingang, aber der Absender ist bekannt: wie "Als Interessent
        // anlegen" im Deck den Verweis setzen, damit es in der Kundenakte steht.
        if ($kunde !== null && $projekt->customer_id !== $kunde->getKey()) {
            $ticket->forceFill(['interessent_id' => $kunde->getKey()])->save();
        }

        $ticket->load(['customer', 'project']);
        $von = self::absender($daten);

        Benachrichtigung::nachInnen(
            $ticket,
            Notification::make()
                ->title('Mail von '.$von.($kunde ? ' ('.$kunde->name.')' : ''))
                ->body($ticket->kennung().' · '.$ticket->project->name.' — '.$ticket->titel)
                ->icon('heroicon-o-envelope')
                ->color('info')
                ->actions([Benachrichtigung::knopf('Ansehen', Benachrichtigung::urlIntern($ticket))]),
            MailEreignis::Anliegen,
        );

        return [
            ...self::ergebnis($ticket, 'neu'),
            'verweis_auf' => $archiviert?->kennung(),
        ];
    }

    // ------------------------------------------------------------ Helfer

    /** Gab es diese Mail schon — als Ticket oder als Eintrag an einem? */
    private static function schonDa(string $messageId): ?Ticket
    {
        $ticket = Ticket::query()->mitArchiv()->where('external_ref', $messageId)->first();

        if ($ticket !== null) {
            return $ticket;
        }

        return Comment::query()->where('mail_message_id', $messageId)->first()?->ticket;
    }

    /** "Re: AW: WG: Angebot" wird "Angebot". */
    public static function titel(string $betreff): string
    {
        $titel = trim($betreff);

        do {
            $vorher = $titel;
            $titel = trim((string) preg_replace('/^\s*(re|aw|wg|fw|fwd|antw|sv|vs)\s*(\[\d+\])?\s*:\s*/iu', '', $titel));
        } while ($titel !== $vorher);

        return Str::limit($titel !== '' ? $titel : '(ohne Betreff)', 255, '');
    }

    /** @param  array<string, mixed>  $daten */
    private static function absender(array $daten): string
    {
        $name = trim((string) ($daten['von_name'] ?? ''));
        $email = trim((string) ($daten['von_email'] ?? ''));

        return match (true) {
            $name !== '' && $email !== '' => "{$name} <{$email}>",
            $name !== '' => $name,
            $email !== '' => $email,
            default => 'Unbekannt',
        };
    }

    /** @param  array<string, mixed>  $daten */
    private static function kopf(array $daten): string
    {
        return implode("\n", array_filter([
            'Von: '.self::absender($daten),
            filled($daten['antwort_an'] ?? null) && $daten['antwort_an'] !== ($daten['von_email'] ?? null)
                ? 'Antwort an: '.$daten['antwort_an'] : null,
            filled($daten['empfangen_am'] ?? null)
                ? 'Empfangen: '.Carbon::parse($daten['empfangen_am'])->timezone(config('app.timezone'))->format('d.m.Y H:i') : null,
            'Betreff: '.trim((string) $daten['betreff']),
        ]));
    }

    /** @param  array<string, mixed>  $daten */
    private static function beschreibung(array $daten, ?Ticket $archiviert): string
    {
        return trim(implode("\n\n", array_filter([
            $archiviert ? 'Folgemail zu '.$archiviert->kennung().' (archiviert).' : null,
            filled($daten['zusammenfassung'] ?? null) ? 'Zusammenfassung: '.trim($daten['zusammenfassung']) : null,
            self::kopf($daten),
            '---',
            trim((string) $daten['text']),
        ])));
    }

    /** @param  array<string, mixed>  $daten */
    private static function eintragText(array $daten): string
    {
        return trim(implode("\n\n", array_filter([
            filled($daten['zusammenfassung'] ?? null) ? 'Zusammenfassung: '.trim($daten['zusammenfassung']) : null,
            'Betreff: '.trim((string) $daten['betreff']),
            trim((string) $daten['text']),
        ])));
    }

    private static function eingangProjekt(): ?Project
    {
        return Project::query()->where('slug', config('ticketsystem.anfragen_projekt'))->first();
    }

    private static function eingangKundeId(): ?int
    {
        return self::eingangProjekt()?->customer_id;
    }

    /**
     * Der erkannte Kunde steht am Ticket — oder, wenn es im Eingang liegt,
     * als Verweis (interessent_id).
     *
     * @return array{ticket: Ticket, ergebnis: string, kunde_erkannt: bool, erkannter_kunde: ?string, wieder_geoeffnet: bool, verweis_auf: ?string}
     */
    private static function ergebnis(Ticket $ticket, string $ergebnis): array
    {
        $ticket->loadMissing(['customer', 'interessent']);
        $kunde = $ticket->customer_id !== self::eingangKundeId() ? $ticket->customer : $ticket->interessent;

        return [
            'ticket' => $ticket,
            'ergebnis' => $ergebnis,
            'kunde_erkannt' => $kunde !== null,
            'erkannter_kunde' => $kunde?->name,
            'wieder_geoeffnet' => false,
            'verweis_auf' => null,
        ];
    }
}
