<?php

namespace App\Http\Middleware;

use App\Enums\Quelle;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Zugang zur Schnittstelle über einen festen Token.
 *
 * Dieselbe Konvention wie beim Lerndex-Workflow: Authorization: Bearer <TOKEN>.
 *
 * Bewusst Token in der .env und keine Token-Tabelle mit Verwaltung im
 * Dashboard. Angefangen hat es mit genau einem Aufrufer, n8n; seit die
 * Website ihre Anfragen einliefert, sind es zwei, mit Sunny am MCP-Server
 * drei. Drei Zeilen in der .env tragen das noch: jeder Token lässt sich
 * einzeln widerrufen, indem man seine Zeile leert oder neu belegt. Eine
 * Tabelle mit Hashes, Ablaufdatum und Oberfläche lohnt erst, wenn die Liste
 * weiter wächst.
 *
 * Welche Token an einer Route gelten, steht an der Route:
 * ApiToken::class.':api,website' für /api/v1, ApiToken::class.':sunny' für
 * /mcp. Ohne Angabe gelten api und website — so war es vor Sunny. Sunnys
 * Token öffnet also /api/v1 nicht, und die beiden anderen öffnen /mcp nicht:
 * wer den Token der Website abgreift, kann damit keine Tickets ändern.
 *
 * Am Token hängt außerdem, woher ein Ticket kommt. Die Quelle wird hier
 * bestimmt und an die Anfrage gehängt — nicht aus einem Feld im Aufruf
 * gelesen, denn das könnte jeder Aufrufer beliebig setzen.
 *
 * Der Vergleich läuft über hash_equals: ein normales === bräuchte für jeden
 * falschen Token unterschiedlich lange und verriete damit Stück für Stück,
 * wie viele Zeichen stimmen.
 */
class ApiToken
{
    /** Unter diesem Namen hängt die Quelle an der Anfrage. */
    public const QUELLE = 'api_quelle';

    /** Welcher Aufrufer unter welchem Konfigurationsschlüssel steht. */
    private const SCHLUESSEL = [
        'api' => 'ticketsystem.api_token',
        'website' => 'ticketsystem.api_token_website',
        'sunny' => 'ticketsystem.api_token_sunny',
    ];

    public function handle(Request $request, Closure $next, string ...$aufrufer): Response
    {
        $aufrufer = $aufrufer === [] ? ['api', 'website'] : $aufrufer;

        // Leere Einträge fliegen heraus, bevor verglichen wird: ein nicht
        // gesetzter Website-Token darf nicht heißen, dass ein leerer
        // Bearer-Wert passt.
        $gueltig = [];

        foreach ($aufrufer as $name) {
            $token = (string) config(self::SCHLUESSEL[$name] ?? throw new \InvalidArgumentException("Unbekannter Aufrufer {$name}."));

            if ($token !== '') {
                $gueltig[$name] = $token;
            }
        }

        // Gar kein Token in der Konfiguration darf nicht bedeuten, dass
        // jeder hereinkommt — dann stünde die Schnittstelle nach einem
        // unvollständigen Deploy offen.
        if ($gueltig === []) {
            return response()->json([
                'fehler' => 'Die Schnittstelle ist nicht eingerichtet.',
            ], 503);
        }

        $gesendet = (string) $request->bearerToken();
        $quelle = null;

        // Ohne vorzeitigen Abbruch: jeder Token wird verglichen, damit die
        // Antwortzeit nicht verrät, an welchem es gelegen hat.
        foreach ($gueltig as $name => $erwartet) {
            if ($gesendet !== '' && hash_equals($erwartet, $gesendet)) {
                $quelle ??= Quelle::from($name);
            }
        }

        if ($quelle === null) {
            return response()->json([
                'fehler' => 'Kein gültiger Token.',
            ], 401);
        }

        $request->attributes->set(self::QUELLE, $quelle);

        return $next($request);
    }
}
