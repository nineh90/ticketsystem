<?php

use App\Http\Controllers\Api\MailController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\Api\UebersichtController;
use App\Http\Middleware\ApiToken;
use Illuminate\Support\Facades\Route;

/*
 * Schnittstelle für n8n und die Website.
 *
 * Alle Routen hinter einem der beiden Token (TICKET_API_TOKEN für n8n,
 * TICKET_API_TOKEN_WEBSITE für die Website). Sunnys Token gilt hier
 * ausdrücklich nicht, sie hat ihren eigenen Weg (routes/ai.php). Zusätzlich ein
 * Drosselwert: 60 Aufrufe je Minute reichen für einen Mail-Abgleich mit
 * Abstand und begrenzen den Schaden, falls ein Workflow in eine Schleife
 * gerät — was bei n8n schneller passiert, als einem lieb ist.
 */
Route::middleware([ApiToken::class.':api,website', 'throttle:60,1'])
    ->prefix('v1')
    ->group(function () {
        Route::get('/projects', [TicketController::class, 'projekte']);
        Route::post('/tickets', [TicketController::class, 'anlegen']);
        Route::get('/uebersicht', UebersichtController::class);
    });

// Kundenmails aus n8n ("Mail – Eingang"). Nur mit dem n8n-Token: die Website
// liefert Anfragen über /tickets, Mails aus dem Postfach kommen nur von n8n.
Route::middleware([ApiToken::class.':api', 'throttle:120,1'])
    ->prefix('v1')
    ->group(function () {
        Route::post('/mails', MailController::class);
    });
