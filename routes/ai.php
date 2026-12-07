<?php

use App\Http\Middleware\ApiToken;
use App\Http\Middleware\NurIntern;
use App\Http\Middleware\SunnyHandelt;
use App\Mcp\Servers\DeckServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
 * Der MCP-Server für Sunny (docs/sunny.md).
 *
 * Die Reihenfolge der Middleware ist die Reihenfolge der Fragen:
 *
 *   NurIntern       kommt der Aufruf aus dem Docker-Netz? Sonst 404 —
 *                   über intern.nils-digital.de gibt es /mcp nicht.
 *   ApiToken:sunny  stimmt Sunnys Token? Ist keiner gesetzt: 503.
 *                   Die Token von n8n und Website gelten hier nicht.
 *   throttle        120 Aufrufe je Minute. Sunny ruft für eine Frage
 *                   mehrere Werkzeuge; eine Schleife soll trotzdem enden.
 *   SunnyHandelt    für wen sie handelt, und ab hier geht nichts mehr an
 *                   Kunden.
 *
 * Ohne Sitzung und Cookies: die Datei wird ohne die web-Gruppe geladen
 * (McpServiceProvider), also auch ohne CSRF-Prüfung — der Token ersetzt sie.
 */
Route::middleware([NurIntern::class, ApiToken::class.':sunny', 'throttle:120,1', SunnyHandelt::class])
    ->group(function () {
        Mcp::web('/mcp', DeckServer::class);
    });
