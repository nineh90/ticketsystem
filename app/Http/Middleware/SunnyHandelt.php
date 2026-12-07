<?php

namespace App\Http\Middleware;

use App\Enums\Quelle;
use App\Support\Stellvertretung;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Für die Dauer des Aufrufs handelt Sunny für Nils.
 *
 * Läuft nach ApiToken:sunny. Setzt zweierlei:
 *
 *  - die Stellvertretung (Support\Stellvertretung): Quelle "sunny" und der
 *    Nutzer, dessen Rechte gelten. Solange sie läuft, geht keine Meldung an
 *    einen Kundenzugang.
 *  - den angemeldeten Nutzer, ohne Sitzung. Davon hängen Dinge ab, die
 *    nicht wissen, dass es Sunny gibt: der Verursacher im Verlauf
 *    (activitylog), "wer sich selbst zuteilt, bekommt keine Meldung" im
 *    TicketObserver, die Policies.
 *
 * Später soll ein anderer handelnder Nutzer mitgegeben werden können (Kevin,
 * mit den Rechten seiner Rolle). Das ist dann eine Zeile hier — die
 * Werkzeuge lesen den Nutzer ausschließlich über Stellvertretung::nutzer().
 */
class SunnyHandelt
{
    public function handle(Request $request, Closure $next): Response
    {
        // Doppelt hält besser: ohne den Sunny-Token kommt hier niemand an.
        abort_unless($request->attributes->get(ApiToken::QUELLE) === Quelle::Sunny, 401);

        $nutzer = Stellvertretung::sunnyHandeltFuer();

        if ($nutzer === null) {
            return response()->json([
                'fehler' => 'Für Sunny ist kein aktiver Admin eingerichtet (TICKET_SUNNY_HANDELT_FUER).',
            ], 503);
        }

        Stellvertretung::beginnen(Quelle::Sunny, $nutzer);
        Auth::setUser($nutzer);

        // Sunny ruft über http://ticketsystem/mcp. Ohne diese Zeile bauten
        // Laravel und Filament jeden Link mit diesem Host — in Sunnys
        // Antworten und in den Meldungen, die ein Observer dabei auslöst,
        // stünde dann https://ticketsystem/tickets/…, was außerhalb des
        // Servers nichts öffnet. Dieselbe Falle wie bei
        // Ticket::oeffentlicheAdresse().
        $adresse = rtrim((string) config('app.url'), '/');
        URL::forceRootUrl($adresse);
        URL::forceScheme(parse_url($adresse, PHP_URL_SCHEME) ?: 'https');

        try {
            return $next($request);
        } finally {
            Stellvertretung::beenden();
            Auth::forgetUser();
            // Zurück auf den Normalfall — sonst baute ein zweiter Aufruf im
            // selben Prozess (Tests, ein späterer Dauerprozess) seine Links
            // weiter mit dieser Adresse.
            URL::forceRootUrl(null);
            URL::forceScheme(app()->environment('production') ? 'https' : null);
        }
    }
}
