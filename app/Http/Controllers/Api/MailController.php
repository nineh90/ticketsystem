<?php

namespace App\Http\Controllers\Api;

use App\Enums\Prioritaet;
use App\Http\Controllers\Controller;
use App\Models\Ticket;
use App\Support\Kundenmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/mails — Kundenmails aus n8n ("Mail – Eingang").
 *
 * Nur mit dem n8n-Token (TICKET_API_TOKEN), nicht mit dem der Website. Was
 * mit der Mail passiert, steht in Support\Kundenmail. Es geht nichts an den
 * Kunden.
 */
class MailController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $daten = $request->validate([
            'message_id' => ['required', 'string', 'max:255'],
            'thread_id' => ['required', 'string', 'max:255'],
            'von_email' => ['nullable', 'email', 'max:255'],
            'von_name' => ['nullable', 'string', 'max:255'],
            'antwort_an' => ['nullable', 'email', 'max:255'],
            'betreff' => ['required', 'string', 'max:1000'],
            'text' => ['required', 'string', 'max:20000'],
            'empfangen_am' => ['nullable', 'date'],
            'kategorie' => ['nullable', 'string', 'max:50'],
            'unterart' => ['nullable', 'string', 'max:50'],
            'projekt' => ['nullable', 'string', 'max:255'],
            'zusammenfassung' => ['nullable', 'string', 'max:2000'],
            'prioritaet' => ['nullable', Rule::enum(Prioritaet::class)],
            'frist' => ['nullable', 'date_format:Y-m-d'],
            'gmail_link' => ['nullable', 'url:https', 'max:1000'],
        ]);

        $ergebnis = Kundenmail::eingang($daten);

        return response()->json([
            'ticket' => $this->darstellen($ergebnis['ticket']),
            'ergebnis' => $ergebnis['ergebnis'],
            'neu' => $ergebnis['ergebnis'] === 'neu',
            'kunde_erkannt' => $ergebnis['kunde_erkannt'],
            // Liegt das Ticket im Eingang, steht der erkannte Kunde nur hier.
            'erkannter_kunde' => $ergebnis['erkannter_kunde'],
            'wieder_geoeffnet' => $ergebnis['wieder_geoeffnet'],
            'verweis_auf' => $ergebnis['verweis_auf'],
        ], $ergebnis['ergebnis'] === 'neu' ? 201 : 200);
    }

    /** @return array<string, mixed> */
    private function darstellen(Ticket $ticket): array
    {
        $ticket->loadMissing(['customer', 'project', 'status']);

        return [
            'id' => $ticket->id,
            'kennung' => $ticket->kennung(),
            'titel' => $ticket->titel,
            'status' => $ticket->status->name,
            'kunde' => $ticket->customer->name,
            'projekt' => $ticket->project->name,
            'archiviert' => $ticket->istArchiviert(),
            'url' => $ticket->oeffentlicheAdresse(),
        ];
    }
}
