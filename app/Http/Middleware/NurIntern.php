<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Nur über das Docker-Netz, nie über die öffentliche Domain.
 *
 * Der MCP-Server ist für Sunny gedacht, die im selben Netz (n8n_default)
 * läuft und http://ticketsystem/mcp ruft. Über intern.nils-digital.de soll
 * er gar nicht erst antworten — auch nicht mit "falscher Token": wer von
 * außen probiert, bekommt dieselbe 404 wie für jede Adresse, die es nicht
 * gibt.
 *
 * Woran man den Weg erkennt: jede Anfrage von außen kommt durch Traefik,
 * und Traefik setzt immer X-Forwarded-For (und X-Forwarded-Host). Ein
 * Aufrufer draußen kann das nicht verhindern — Traefik überschreibt, was er
 * mitschickt, statt es wegzulassen. Ein Aufruf im Docker-Netz geht direkt an
 * den Container und trägt keinen der beiden Köpfe.
 *
 * Zusätzlich muss der Host-Kopf einer der erwarteten internen Namen sein
 * (ticketsystem.mcp_hosts). Gelesen wird der rohe Kopf und nicht
 * $request->getHost(): trustProxies('*') (bootstrap/app.php) lässt
 * getHost() dem X-Forwarded-Host folgen, und genau dem trauen wir hier
 * nicht.
 *
 * Bewusst in der Anwendung und nicht als Traefik-Regel: am gemeinsamen
 * Traefik wird nichts geändert, und eine Regel hier lässt sich testen.
 */
class NurIntern
{
    public function handle(Request $request, Closure $next): Response
    {
        $host = strtolower(explode(':', (string) $request->headers->get('host'))[0]);

        $vonAussen = $request->headers->has('x-forwarded-for')
            || $request->headers->has('x-forwarded-host')
            || $request->headers->has('forwarded')
            || ! in_array($host, (array) config('ticketsystem.mcp_hosts'), true);

        abort_if($vonAussen, 404);

        return $next($request);
    }
}
