<?php

namespace App\Mcp\Tools;

use App\Enums\DokumentStand;
use App\Mcp\Aufloesen;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use App\Models\Dokument;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use App\Support\Dauer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * "Lohnt sich das?" — gebuchte Zeit je Kunde und Projekt, daneben die
 * Rechnungen desselben Zeitraums.
 *
 * Das Deck kennt keine Stundensätze und soll keine kennen (die Rechnungen
 * schreibt Nils in sevDesk). Was es kennt, sind die Beträge der Rechnungen,
 * die als Dokument in der Kundenakte liegen. Daraus wird ein grober Wert
 * "Euro je gearbeiteter Stunde": Rechnungsbetrag im Zeitraum geteilt durch
 * alle gebuchten Stunden im Zeitraum. Grob, weil eine Rechnung im März
 * Arbeit aus dem Februar abdecken kann; über ein paar Monate gleicht sich
 * das aus. Das steht so auch in der Antwort.
 *
 * Gezählt werden nur beendete Buchungen: eine laufende Uhr steht noch mit
 * null Minuten in der Tabelle.
 */
#[Name('zeiten_auswerten')]
#[Title('Zeiten auswerten')]
#[Description('Gebuchte Zeit je Kunde und Projekt in einem Zeitraum (Vorgabe: die letzten 12 Monate), mit abrechenbar/offen/abgerechnet und den Rechnungsbeträgen desselben Zeitraums.')]
#[IsReadOnly]
class ZeitenAuswerten extends Werkzeug
{
    private const KUNDEN_MAX = 50;

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'kunde' => ['sometimes', 'nullable', 'string', 'max:100'],
            'projekt' => ['sometimes', 'nullable', 'string', 'max:100'],
            'von' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'bis' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        $nutzer = $this->nutzer();
        $zone = config('app.timezone');

        $von = filled($daten['von'] ?? null)
            ? Carbon::createFromFormat('Y-m-d', $daten['von'], $zone)->startOfDay()
            : today($zone)->startOfMonth()->subMonths(11);
        $bis = filled($daten['bis'] ?? null)
            ? Carbon::createFromFormat('Y-m-d', $daten['bis'], $zone)->startOfDay()
            : today($zone);

        if ($bis->lt($von)) {
            return $this->fehler('bis liegt vor von.');
        }

        $kunde = null;

        if (filled($daten['kunde'] ?? null)) {
            $kunde = Aufloesen::kunde($daten['kunde'], $nutzer);

            if (! $kunde instanceof Customer) {
                return $this->mehrdeutig('Kunde', $daten['kunde'], $kunde);
            }
        }

        $projekt = null;

        if (filled($daten['projekt'] ?? null)) {
            $projekt = Aufloesen::projekt($daten['projekt'], $nutzer, $kunde);

            if (! $projekt instanceof Project) {
                return $this->mehrdeutig('Projekt', $daten['projekt'], $projekt);
            }
        }

        $zeilen = $this->zeiten($nutzer, $von, $bis, $kunde, $projekt);
        $rechnungen = $this->rechnungen($nutzer, $von, $bis, $kunde ?? $projekt?->customer, $projekt);

        $kunden = Customer::query()->whereKey($zeilen->pluck('kunde_id')->merge($rechnungen->pluck('kunde_id'))->unique())->get()->keyBy('id');
        $projekte = Project::query()->whereKey($zeilen->pluck('projekt_id')->merge($rechnungen->pluck('projekt_id'))->filter()->unique())->get()->keyBy('id');

        $jeKunde = $kunden
            ->map(function (Customer $k) use ($zeilen, $rechnungen, $projekte) {
                $eigene = $zeilen->where('kunde_id', $k->id);
                $eigeneRechnungen = $rechnungen->where('kunde_id', $k->id);

                $projektIds = $eigene->pluck('projekt_id')->merge($eigeneRechnungen->pluck('projekt_id'))->filter()->unique();

                return [
                    'kunde' => $k->name,
                    'kuerzel' => $k->kuerzel,
                    ...$this->kennzahlen($eigene, $eigeneRechnungen),
                    'projekte' => $projektIds
                        ->map(fn ($id) => [
                            'projekt' => $projekte[$id]?->name,
                            ...$this->kennzahlen($eigene->where('projekt_id', $id), $eigeneRechnungen->where('projekt_id', $id)),
                        ])
                        ->sortByDesc('minuten')
                        ->values()
                        ->all(),
                    // Rechnungen, die keinem Projekt zugeordnet sind, zählen
                    // beim Kunden mit, aber bei keinem Projekt.
                    'rechnungen_ohne_projekt' => round((float) $eigeneRechnungen->whereNull('projekt_id')->sum('betrag'), 2),
                ];
            })
            ->sortByDesc('minuten')
            ->values();

        return $this->antwort([
            'zeitraum' => ['von' => $von->toDateString(), 'bis' => $bis->toDateString()],
            'kunde' => $kunde?->name,
            'projekt' => $projekt?->name,
            'gesamt' => $this->kennzahlen($zeilen, $rechnungen),
            'je_kunde' => $jeKunde->take(self::KUNDEN_MAX)->all(),
            'weitere_kunden' => max(0, $jeKunde->count() - self::KUNDEN_MAX),
            'je_person' => $this->jePerson($nutzer, $von, $bis, $kunde, $projekt),
            'laufende_uhren_nicht_mitgezaehlt' => TimeEntry::query()->sichtbarFuer($nutzer)->laufend()->count(),
            'hinweis' => 'Das Deck kennt keine Stundensätze. euro_je_stunde = Rechnungsbeträge (ohne stornierte) im Zeitraum geteilt durch alle gebuchten Stunden im Zeitraum, also ein grober Wert: eine Rechnung kann Arbeit aus einem anderen Monat abdecken. Rechnungen, die nicht als Dokument im Deck liegen, fehlen.',
        ]);
    }

    /**
     * Beendete Buchungen im Zeitraum, je Kunde und Projekt summiert.
     *
     * @return Collection<int, object>
     */
    private function zeiten(User $nutzer, Carbon $von, Carbon $bis, ?Customer $kunde, ?Project $projekt): Collection
    {
        return $this->buchungen($nutzer, $von, $bis, $kunde, $projekt)
            ->groupBy('tickets.customer_id', 'tickets.project_id')
            ->selectRaw(<<<'SQL'
                tickets.customer_id as kunde_id,
                tickets.project_id as projekt_id,
                count(*) as buchungen,
                sum(time_entries.minuten) as minuten,
                sum(case when time_entries.abrechenbar then time_entries.minuten else 0 end) as abrechenbar,
                sum(case when time_entries.abrechenbar and time_entries.dokument_id is null then time_entries.minuten else 0 end) as offen,
                sum(case when time_entries.dokument_id is not null then time_entries.minuten else 0 end) as abgerechnet
                SQL)
            ->toBase()
            ->get();
    }

    /** @return list<array<string, mixed>> */
    private function jePerson(User $nutzer, Carbon $von, Carbon $bis, ?Customer $kunde, ?Project $projekt): array
    {
        $zeilen = $this->buchungen($nutzer, $von, $bis, $kunde, $projekt)
            ->groupBy('time_entries.user_id')
            ->selectRaw('time_entries.user_id as user_id, sum(time_entries.minuten) as minuten')
            ->toBase()
            ->get();

        $namen = User::query()->whereKey($zeilen->pluck('user_id'))->pluck('name', 'id');

        return $zeilen
            ->sortByDesc('minuten')
            ->map(fn (object $z) => [
                'wer' => $namen[$z->user_id] ?? null,
                'minuten' => (int) $z->minuten,
                'stunden' => Dauer::alsStunden((int) $z->minuten),
            ])
            ->values()
            ->all();
    }

    private function buchungen(User $nutzer, Carbon $von, Carbon $bis, ?Customer $kunde, ?Project $projekt)
    {
        return TimeEntry::query()
            ->join('tickets', 'tickets.id', '=', 'time_entries.ticket_id')
            // Als Unterabfrage statt direkt: sichtbarFuer filtert auf
            // user_id, und nach dem Join wäre die Spalte nicht eindeutig.
            ->whereIn('time_entries.id', TimeEntry::query()->sichtbarFuer($nutzer)->select('time_entries.id'))
            ->whereNotNull('time_entries.beendet_am')
            ->where('time_entries.gestartet_am', '>=', $von)
            ->where('time_entries.gestartet_am', '<', $bis->copy()->addDay())
            ->when($kunde, fn ($q) => $q->where('tickets.customer_id', $kunde->getKey()))
            ->when($projekt, fn ($q) => $q->where('tickets.project_id', $projekt->getKey()));
    }

    /**
     * Rechnungen im Zeitraum (nach Rechnungsdatum), ohne stornierte.
     *
     * @return Collection<int, object>
     */
    private function rechnungen(User $nutzer, Carbon $von, Carbon $bis, ?Customer $kunde, ?Project $projekt): Collection
    {
        return Dokument::query()
            ->sichtbarFuer($nutzer)
            ->rechnungen()
            ->where('stand', '!=', DokumentStand::Storniert->value)
            ->whereNotNull('betrag')
            ->whereBetween('datum', [$von->toDateString(), $bis->toDateString()])
            ->when($kunde, fn ($q) => $q->where('customer_id', $kunde->getKey()))
            ->when($projekt, fn ($q) => $q->where('project_id', $projekt->getKey()))
            ->groupBy('customer_id', 'project_id')
            ->selectRaw('customer_id as kunde_id, project_id as projekt_id, count(*) as anzahl, sum(betrag) as betrag')
            ->toBase()
            ->get();
    }

    /**
     * @param  Collection<int, object>  $zeilen
     * @param  Collection<int, object>  $rechnungen
     * @return array<string, mixed>
     */
    private function kennzahlen(Collection $zeilen, Collection $rechnungen): array
    {
        $minuten = (int) $zeilen->sum('minuten');
        $betrag = round((float) $rechnungen->sum('betrag'), 2);

        return [
            'minuten' => $minuten,
            'stunden' => Dauer::alsStunden($minuten),
            'buchungen' => (int) $zeilen->sum('buchungen'),
            'abrechenbar_minuten' => (int) $zeilen->sum('abrechenbar'),
            'nicht_abrechenbar_minuten' => $minuten - (int) $zeilen->sum('abrechenbar'),
            'offen_zum_abrechnen_minuten' => (int) $zeilen->sum('offen'),
            'abgerechnet_minuten' => (int) $zeilen->sum('abgerechnet'),
            'rechnungen' => (int) $rechnungen->sum('anzahl'),
            'rechnungsbetrag' => $betrag,
            'euro_je_stunde' => $minuten > 0 && $betrag > 0 ? round($betrag / ($minuten / 60), 2) : null,
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kunde' => $schema->string()->max(100)->description('Name, Kürzel oder Slug. Leer = alle Kunden.'),
            'projekt' => $schema->string()->max(100)->description('Name oder Slug des Projekts.'),
            'von' => $schema->string()->description('JJJJ-MM-TT. Vorgabe: Monatsanfang vor 11 Monaten.'),
            'bis' => $schema->string()->description('JJJJ-MM-TT, einschließlich. Vorgabe: heute.'),
        ];
    }
}
