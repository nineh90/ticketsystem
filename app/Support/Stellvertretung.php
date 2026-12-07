<?php

namespace App\Support;

use App\Enums\Quelle;
use App\Enums\Rolle;
use App\Models\User;

/**
 * Jemand handelt für einen Menschen von uns — heute Sunny für Nils.
 *
 * Für die Dauer eines Aufrufs am MCP-Server (/mcp) steht hier, wer handelt
 * (die Quelle, "sunny") und für wen (ein Nutzer, dessen Rechte gelten). Die
 * Werkzeuge fragen über nutzer() nach, was sie sehen und tun dürfen — mit
 * denselben Abfragen und Policies wie die Oberfläche. Heute ist das immer
 * Nils' Admin-Zugang. Kommt später Kevin dazu, setzt die Middleware einen
 * anderen Nutzer, und seine Rolle gilt, ohne dass ein Werkzeug sich ändert.
 *
 * Die zweite Aufgabe ist die wichtigere: solange eine Stellvertretung läuft,
 * geht keine Meldung an einen Kundenzugang (Benachrichtigung::zustellen).
 * Sunny ist ein Sprachmodell, das auf Zuruf handelt — was sie tut, prüft
 * Nils im Deck, bevor es beim Kunden ankommt. Die Sperre steht an der einen
 * Stelle, durch die alle Meldungen laufen, und nicht in jedem Werkzeug: ein
 * Observer, der nächstes Jahr dazukommt, ist damit von selbst abgedeckt.
 *
 * Ein Singleton im Container und kein statischer Zustand: mit jedem Aufruf
 * entsteht der Container neu, in den Tests mit jedem Test — ein vergessenes
 * beenden() kann so nicht in den nächsten Aufruf hinüberlaufen.
 */
class Stellvertretung
{
    private ?Quelle $quelle = null;

    private ?User $nutzer = null;

    public static function jetzt(): self
    {
        return app(self::class);
    }

    public static function aktiv(): bool
    {
        return self::jetzt()->quelle !== null;
    }

    public static function beginnen(Quelle $quelle, User $nutzer): void
    {
        $jetzt = self::jetzt();
        $jetzt->quelle = $quelle;
        $jetzt->nutzer = $nutzer;
    }

    public static function beenden(): void
    {
        $jetzt = self::jetzt();
        $jetzt->quelle = null;
        $jetzt->nutzer = null;
    }

    public static function quelle(): ?Quelle
    {
        return self::jetzt()->quelle;
    }

    /** Für wen gehandelt wird — dessen Rechte gelten. */
    public static function nutzer(): ?User
    {
        return self::jetzt()->nutzer;
    }

    /** "Sunny (für Nils)" — wie es im Verlauf steht. */
    public static function anzeige(?Quelle $quelle, ?string $name): string
    {
        $wer = $quelle?->getLabel() ?? 'Jemand';

        return $name !== null && $name !== '' ? "{$wer} (für {$name})" : $wer;
    }

    /**
     * Für wen Sunny handelt.
     *
     * Aus TICKET_SUNNY_HANDELT_FUER, sonst der älteste aktive Admin. Nur
     * aktive Admins kommen in Frage: wer ausgeschieden ist oder nur
     * Mitarbeiter, soll nicht über die Hintertür eines Tokens mehr dürfen.
     * Ist die eingetragene Adresse nicht zu finden, gibt es niemanden — und
     * der MCP-Server bleibt zu, statt für den Falschen zu handeln.
     */
    public static function sunnyHandeltFuer(): ?User
    {
        $abfrage = User::query()
            ->where('aktiv', true)
            ->where('rolle', Rolle::Admin->value);

        $adresse = trim((string) config('ticketsystem.sunny_handelt_fuer'));

        if ($adresse !== '') {
            return $abfrage->whereRaw('lower(email) = ?', [mb_strtolower($adresse)])->first();
        }

        return $abfrage->orderBy('id')->first();
    }
}
