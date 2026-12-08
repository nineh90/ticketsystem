<?php

namespace App\Mcp\Tools;

use App\Enums\Betreuung;
use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\KundenFelder;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use App\Models\Ticket;
use App\Support\Anfrage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Einen Interessenten anlegen ("Am Kai").
 *
 * Über Sunny entsteht nie gleich ein Kunde "An Bord": aus einem Kontakt wird
 * ein Kunde erst, wenn Nils das entscheidet (kunde_aendern oder im Deck).
 * Einen Kundenzugang legt das nicht an, also erfährt niemand draußen davon.
 *
 * Mit aus_ticket wird ein Lead, der bisher als Ticket lag, übernommen: der
 * Interessent verweist auf das Ticket (tickets.interessent_id), das Ticket
 * selbst bleibt, wo es ist. Derselbe Weg wie "Als Interessent anlegen" im
 * Deck (Support\Anfrage).
 *
 * Doppelte Akten sind das größte Risiko. Passt der Name oder eine
 * E-Mail-Adresse schon zu einem Kunden, legt das Werkzeug nichts an und
 * nennt die Treffer, außer es heißt ausdrücklich trotzdem_anlegen.
 */
#[Name('kunde_anlegen')]
#[Title('Interessent anlegen')]
#[Description('Neuen Interessenten (Kunde im Stand "Am Kai") anlegen, mit Kontakten und einer Notiz zur Ansprache. Optional aus einem Lead-Ticket übernehmen. Prüft auf Dubletten.')]
class KundeAnlegen extends Werkzeug
{
    use KundenFelder;

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'kuerzel' => ['sometimes', 'nullable', 'string', 'min:2', 'max:5', 'alpha_num:ascii'],
            'aus_ticket' => ['sometimes', 'nullable', 'string', 'max:300'],
            'trotzdem_anlegen' => ['sometimes', 'boolean'],
            ...$this->stammdatenregeln(),
        ]);

        $nutzer = $this->nutzer();

        if ($nutzer->cannot('create', Customer::class)) {
            return $this->fehler('Keine Berechtigung, Kunden anzulegen.');
        }

        $name = trim($daten['name']);
        $kontakte = $daten['kontakte'] ?? [];

        $ticket = null;

        if (filled($daten['aus_ticket'] ?? null)) {
            $ticket = Aufloesen::ticket($daten['aus_ticket'], $nutzer);

            if ($ticket === null) {
                return $this->fehler("Ticket „{$daten['aus_ticket']}“ nicht gefunden.");
            }

            if ($ticket->interessent_id !== null) {
                return $this->fehler('Dieses Ticket ist schon übernommen, es verweist auf '.$ticket->interessent->name.'.', [
                    'kunde' => Darstellung::kunde($ticket->interessent),
                ]);
            }

            // Absender aus einem Website-Ticket wird Kontakt, wenn sonst keiner kommt.
            if ($kontakte === [] && (filled($ticket->absender_name) || filled($ticket->absender_email))) {
                $kontakte[] = array_filter([
                    'name' => $ticket->absender_name ?: $ticket->absender_email,
                    'email' => $ticket->absender_email,
                    'hauptkontakt' => true,
                ], fn ($wert) => $wert !== null);
            }
        }

        if (! ($daten['trotzdem_anlegen'] ?? false)) {
            $dubletten = $this->dubletten($name, $daten['email'] ?? null, $kontakte);

            if ($dubletten !== []) {
                return $this->fehler('Es gibt schon einen Kunden, der passen könnte. Nichts angelegt. Bitte nachfragen; ist es wirklich ein anderer, mit trotzdem_anlegen: true wiederholen.', [
                    'treffer' => $dubletten,
                ]);
            }
        }

        $kuerzel = filled($daten['kuerzel'] ?? null) ? Str::upper($daten['kuerzel']) : Anfrage::kuerzelVorschlag($name);

        if ($kuerzel === '') {
            return $this->fehler('Für diesen Namen ist kein Kürzel mehr frei. Bitte eins angeben (2–5 Buchstaben oder Ziffern).');
        }

        if (Customer::whereRaw('upper(kuerzel) = ?', [$kuerzel])->exists()) {
            return $this->fehler("Das Kürzel {$kuerzel} ist schon vergeben.");
        }

        $kunde = DB::transaction(function () use ($daten, $name, $kuerzel, $kontakte, $ticket) {
            $kunde = new Customer([
                'name' => $name,
                'slug' => Anfrage::freierSlug($name),
                'kuerzel' => $kuerzel,
                ...$this->stammdaten($daten),
            ]);
            $kunde->betreuung = Betreuung::Interessent;

            if (filled($daten['ansprache'] ?? null)) {
                $this->anspracheVermerken($kunde, $daten['ansprache']);
            }

            $kunde->save();

            // Der erste Kontakt ist Hauptkontakt, wenn keiner ausdrücklich gesetzt ist.
            if ($kontakte !== [] && ! collect($kontakte)->contains(fn ($k) => ($k['hauptkontakt'] ?? false) === true)) {
                $kontakte[0]['hauptkontakt'] = true;
            }

            $this->kontakteSichern($kunde, $kontakte);

            $ticket?->forceFill(['interessent_id' => $kunde->getKey()])->save();

            return $kunde;
        });

        return $this->antwort([
            'angelegt' => true,
            'kunde' => [...Darstellung::kunde($kunde->fresh()), 'notizen' => $kunde->notizen],
            'kontakte' => $this->kontakteDarstellen($kunde),
            'uebernommen_aus' => $ticket === null ? null : [
                'ticket' => $ticket->kennung(),
                'titel' => $ticket->titel,
                'hinweis' => 'Das Ticket bleibt, wo es ist, und verweist jetzt auf den Interessenten. Abschließen oder archivieren bitte nur auf Zuruf.',
            ],
        ]);
    }

    /**
     * Kunden, die schon so heißen oder eine der Adressen kennen.
     *
     * @param  array<int, array<string, mixed>>  $kontakte
     * @return array<int, array<string, mixed>>
     */
    private function dubletten(string $name, ?string $email, array $kontakte): array
    {
        $adressen = collect([$email, ...array_column($kontakte, 'email')])
            ->filter()
            ->map(fn (string $a) => Str::lower(trim($a)))
            ->unique()
            ->values();

        return Customer::query()
            ->where(function (Builder $q) use ($name, $adressen) {
                $q->whereRaw('lower(name) = ?', [Str::lower($name)])
                    ->orWhere('name', 'ilike', Aufloesen::enthaelt($name));

                if ($adressen->isNotEmpty()) {
                    $q->orWhereIn(DB::raw('lower(email)'), $adressen)
                        ->orWhereHas('kontakte', fn (Builder $k) => $k->whereIn(DB::raw('lower(email)'), $adressen));
                }
            })
            ->orderBy('name')
            ->limit(10)
            ->get()
            ->map(Darstellung::kunde(...))
            ->all();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->min(2)->max(255)->required()->description('Firma oder Person.'),
            'kuerzel' => $schema->string()->min(2)->max(5)
                ->description('Steht in jeder Ticketnummer (LDX-42). Ohne Angabe wird eins vorgeschlagen; später nur im Deck änderbar.'),
            'aus_ticket' => $schema->string()->max(300)
                ->description('Lead-Ticket, aus dem der Interessent entsteht (z. B. NID-57). Das Ticket bleibt und verweist auf ihn.'),
            'trotzdem_anlegen' => $schema->boolean()
                ->description('Nur nach Rückfrage: anlegen, obwohl ein ähnlicher Kunde gefunden wurde.'),
            ...$this->stammdatenfelder($schema),
        ];
    }
}
