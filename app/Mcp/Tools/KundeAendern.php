<?php

namespace App\Mcp\Tools;

use App\Enums\Betreuung;
use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\KundenFelder;
use App\Mcp\Werkzeug;
use App\Models\Customer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Stammdaten, Stand, Kontakte und Ansprache eines Kunden pflegen.
 *
 * Der Stand (betreuung) ist rein intern; im Kundenbereich steht nirgends,
 * in welcher Schublade jemand liegt. Kürzel, Vertrag, Rechnungsdaten und
 * Zugänge bleiben im Deck. Die internen Notizen werden nie ersetzt, eine
 * Ansprache kommt mit Datum unten dazu. Was vorher in den geänderten Feldern
 * stand, kommt in der Antwort zurück (vorher), denn die Kundenakte hat
 * keinen Verlauf.
 */
#[Name('kunde_aendern')]
#[Title('Kunde ändern')]
#[Description('Stammdaten, Stand (interessent, aktiv, ruhend, beendet), Kontakte oder eine Notiz zur Ansprache eines Kunden ändern bzw. ergänzen. Kürzel, Vertrag und Zugänge nur im Deck.')]
class KundeAendern extends Werkzeug
{
    use KundenFelder;

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'kunde' => ['required', 'string', 'max:100'],
            'name' => ['sometimes', 'string', 'min:2', 'max:255'],
            'betreuung' => ['sometimes', 'string', 'in:'.implode(',', array_column(Betreuung::cases(), 'value'))],
            ...$this->stammdatenregeln(),
        ]);

        $nutzer = $this->nutzer();
        $kunde = Aufloesen::kunde($daten['kunde'], $nutzer);

        if (! $kunde instanceof Customer) {
            return $this->mehrdeutig('Kunde', $daten['kunde'], $kunde);
        }

        if ($nutzer->cannot('update', $kunde)) {
            return $this->fehler('Keine Berechtigung, diesen Kunden zu ändern.');
        }

        $felder = ['name', 'betreuung', 'ansprache', 'kontakte', ...self::STAMMDATEN];

        if (array_intersect(array_keys($daten), $felder) === []) {
            return $this->fehler('Nichts zu ändern. Möglich sind: '.implode(', ', $felder).'.');
        }

        $kontakte = $daten['kontakte'] ?? [];
        $gesperrt = $this->kontaktMitZugang($kunde, $kontakte);

        if ($gesperrt !== null) {
            return $this->fehler("Am Kontakt {$gesperrt} hängt ein Kundenzugang. Den pflegt der Kunde selbst oder Nils im Deck. Nichts geändert.");
        }

        $werte = $this->stammdaten($daten);

        if (array_key_exists('name', $daten)) {
            $werte['name'] = trim($daten['name']);
        }

        if (array_key_exists('betreuung', $daten)) {
            $werte['betreuung'] = Betreuung::from($daten['betreuung']);
        }

        $vorher = [];

        foreach ($werte as $feld => $wert) {
            $alt = $kunde->{$feld};
            $altVergleich = $alt instanceof Betreuung ? $alt->value : $alt;
            $neuVergleich = $wert instanceof Betreuung ? $wert->value : $wert;

            if ($altVergleich !== $neuVergleich) {
                $vorher[$feld] = $alt instanceof Betreuung ? $alt->getLabel() : $alt;
            }
        }

        $kontaktErgebnis = DB::transaction(function () use ($kunde, $werte, $daten, $kontakte) {
            $kunde->fill($werte);

            if (filled($daten['ansprache'] ?? null)) {
                $this->anspracheVermerken($kunde, $daten['ansprache']);
            }

            $kunde->save();

            return $this->kontakteSichern($kunde, $kontakte);
        });

        return $this->antwort([
            'geaendert' => array_keys($vorher),
            'vorher' => $vorher,
            'ansprache_vermerkt' => filled($daten['ansprache'] ?? null),
            'kontakte_angelegt' => $kontaktErgebnis['angelegt'],
            'kontakte_geaendert' => $kontaktErgebnis['geaendert'],
            'kunde' => [...Darstellung::kunde($kunde->fresh()), 'notizen' => $kunde->notizen],
            'kontakte' => $this->kontakteDarstellen($kunde),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kunde' => $schema->string()->max(100)->required()->description('Name, Kürzel oder Slug des Kunden.'),
            'name' => $schema->string()->min(2)->max(255),
            'betreuung' => $schema->string()->enum(array_column(Betreuung::cases(), 'value'))
                ->description('interessent (Am Kai), aktiv (An Bord), ruhend (Vor Anker), beendet (Von Bord). Nur intern.'),
            ...$this->stammdatenfelder($schema),
        ];
    }
}
