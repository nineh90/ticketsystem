<?php

namespace App\Mcp\Tools;

use App\Enums\DokumentArt;
use App\Enums\Quelle;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Comment;
use App\Models\Dokument;
use App\Models\Ticket;
use App\Models\Treffen;
use App\Models\User;
use App\Models\Wiedervorlage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * "Was steht an?" — heute und diese Woche, in einem Aufruf.
 *
 * Die drei Zahlen kommen aus denselben Scopes wie GET /api/v1/uebersicht
 * (UebersichtController), damit Sunny und das Dashboard der Website nie
 * Verschiedenes zählen. Den Controller selbst aufzurufen passt nicht: er
 * antwortet ohne Nutzerfilter und in einer Form, die der Website gehört.
 */
#[Name('uebersicht')]
#[Title('Übersicht')]
#[Description('Was ansteht: Tickets nach Priorität, überfällig, diese Woche fällig, Wiedervorlagen, Treffen der nächsten 7 Tage, offene Angebote, Entwürfe zur Freigabe, neue Kundenmails, Neues seit gestern.')]
#[IsReadOnly]
class Uebersicht extends Werkzeug
{
    /** Je Abschnitt höchstens so viele Zeilen — die Zahl daneben sagt, wie viele es insgesamt sind. */
    private const JE_ABSCHNITT = 10;

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'je_abschnitt' => ['sometimes', 'integer', 'min:1', 'max:'.self::GRENZE_MAX],
        ]);

        $grenze = (int) ($daten['je_abschnitt'] ?? self::JE_ABSCHNITT);
        $nutzer = $this->nutzer();
        $tickets = fn () => Ticket::query()->sichtbarFuer($nutzer)->with(Darstellung::TICKET_BEZUEGE);
        $abschnitt = function ($abfrage) use ($grenze) {
            return [
                'anzahl' => (clone $abfrage)->count(),
                'tickets' => $abfrage->limit($grenze)->get()->map(Darstellung::ticket(...))->all(),
            ];
        };

        $seitGestern = today()->subDay();

        return $this->antwort([
            'stand' => now()->toIso8601String(),
            'zahlen' => [
                'offen' => $tickets()->offen()->count(),
                'wartet_auf_uns' => $tickets()->wartetAufUns()->count(),
                'anfragen_offen' => $tickets()->offen()
                    ->whereHas('project', fn ($q) => $q->where('slug', config('ticketsystem.anfragen_projekt')))
                    ->count(),
            ],
            'offen_nach_prioritaet' => $abschnitt(Darstellung::nachPrioritaet($tickets()->offen())),
            'ueberfaellig' => $abschnitt($tickets()->ueberfaellig()->orderBy('faellig_am')),
            'faellig_diese_woche' => $abschnitt($tickets()->faelligBis(today()->endOfWeek())->orderBy('faellig_am')),
            // Fürs Tagesbriefing: was heute dran oder überfällig ist (NID-65).
            'wiedervorlagen_faellig' => [
                'anzahl' => Wiedervorlage::query()->sichtbarFuer($nutzer)->faellig()->count(),
                'eintraege' => Wiedervorlage::query()->sichtbarFuer($nutzer)->faellig()->nachDringlichkeit()
                    ->limit($grenze)->get()->map(Darstellung::wiedervorlage(...))->all(),
            ],
            'treffen_naechste_7_tage' => Treffen::query()
                ->sichtbarFuer($nutzer)
                ->nichtAbgesagt()
                ->bevorstehend()
                ->where('beginnt_am', '<=', now()->addDays(7))
                ->alsNaechstes()
                ->limit($grenze)
                ->get()
                ->map(Darstellung::treffen(...))
                ->all(),
            'offene_angebote' => Dokument::query()
                ->sichtbarFuer($nutzer)
                ->where('art', DokumentArt::Angebot->value)
                ->offen()
                ->orderBy('faellig_am')
                ->limit($grenze)
                ->get()
                ->map(Darstellung::angebot(...))
                ->all(),
            // Kundenmails seit gestern früh: neue Tickets und Folgemails.
            'neue_mails' => $this->neueMails($nutzer, $grenze),
            // Antwort-Entwürfe, die Nils noch freigeben muss (NID-65).
            'entwuerfe_warten' => Comment::query()
                ->wartenAufFreigabe()
                // Die Beziehung findet auch archivierte Tickets; hier zählen sie nicht.
                ->whereHas('ticket', fn ($q) => $q->whereNull('archiviert_at')->sichtbarFuer($nutzer))
                ->with('ticket.customer')
                ->oldest()
                ->limit($grenze)
                ->get()
                ->map(fn (Comment $k) => [
                    'entwurf_id' => $k->id,
                    'ticket' => $k->ticket->kennung(),
                    'titel' => $k->ticket->titel,
                    'seit' => $k->created_at->toIso8601String(),
                    'auszug' => str($k->body)->squish()->limit(160)->toString(),
                    'url' => $k->ticket->oeffentlicheAdresse(),
                ])
                ->all(),
            'neu_seit_gestern' => [
                'tickets' => $abschnitt($tickets()->where('created_at', '>=', $seitGestern)->latest('created_at')),
                'antworten_von_kunden' => Comment::query()
                    ->where('created_at', '>=', $seitGestern)
                    ->where('ist_intern', false)
                    ->whereHas('autor', fn ($q) => $q->where('rolle', 'kunde'))
                    ->whereIn('ticket_id', Ticket::query()->sichtbarFuer($nutzer)->select('tickets.id'))
                    ->with(['ticket' => fn ($q) => $q->with(Darstellung::TICKET_BEZUEGE), 'autor:id,name'])
                    ->latest('created_at')
                    ->limit($grenze)
                    ->get()
                    ->map(fn (Comment $k) => [
                        'ticket' => $k->ticket->kennung(),
                        'titel' => $k->ticket->titel,
                        'von' => $k->autor?->name,
                        'am' => $k->created_at->toIso8601String(),
                        'auszug' => str($k->body)->stripTags()->squish()->limit(200)->toString(),
                        'url' => $k->ticket->oeffentlicheAdresse(),
                    ])
                    ->all(),
                'von_sunny_angelegt' => $tickets()->where('quelle', Quelle::Sunny)->where('created_at', '>=', $seitGestern)->count(),
            ],
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function neueMails(User $nutzer, int $grenze): array
    {
        $seit = today()->subDay();

        $neu = Ticket::query()->sichtbarFuer($nutzer)
            ->where('quelle', Quelle::Email->value)
            ->where('created_at', '>=', $seit)
            ->with(Darstellung::TICKET_BEZUEGE)
            ->latest()
            ->limit($grenze)
            ->get()
            ->map(fn (Ticket $t) => [
                'art' => 'neues Ticket',
                'von' => trim(($t->absender_name ?? '').' <'.($t->absender_email ?? '').'>', ' <>'),
                'am' => $t->created_at->toIso8601String(),
                'ticket' => Darstellung::ticket($t),
            ]);

        $folge = Comment::query()
            ->whereNotNull('mail_message_id')
            ->where('created_at', '>=', $seit)
            ->whereHas('ticket', fn ($q) => $q->whereNull('archiviert_at')->sichtbarFuer($nutzer))
            ->with('ticket')
            ->latest()
            ->limit($grenze)
            ->get()
            ->map(fn (Comment $k) => [
                'art' => 'Folgemail',
                'von' => $k->mail_von,
                'am' => $k->created_at->toIso8601String(),
                'ticket' => Darstellung::ticket($k->ticket),
            ]);

        return $neu->concat($folge)->sortByDesc('am')->take($grenze)->values()->all();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'je_abschnitt' => $schema->integer()->min(1)->max(self::GRENZE_MAX)
                ->description('Höchstens so viele Zeilen je Abschnitt (Vorgabe 10).'),
        ];
    }
}
