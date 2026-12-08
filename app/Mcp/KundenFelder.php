<?php

namespace App\Mcp;

use App\Models\Customer;
use App\Models\Kontakt;
use App\Support\Stellvertretung;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;

/**
 * Was kunde_anlegen und kunde_aendern gemeinsam haben: die Stammdaten, die
 * Sunny setzen darf, die Kontakte und die Notiz zur Ansprache.
 *
 * Ausdrücklich nicht dabei: Kürzel (benennt rückwirkend alle Tickets um),
 * Slug, "aktiv", Vertrags- und Rechnungsdaten, Logo, Farbe. Das bleibt im
 * Deck. Kontakte, an denen ein Kundenzugang hängt, fasst Sunny nicht an:
 * deren Telefonnummer pflegt der Kunde in seinem Profil selbst.
 */
trait KundenFelder
{
    /** Stammdaten, die sich direkt übernehmen lassen. */
    private const STAMMDATEN = ['email', 'telefon', 'website', 'ansprechpartner', 'strasse', 'plz', 'ort'];

    private const KONTAKTE_MAX = 10;

    /** @return array<string, array<int, string>> */
    private function stammdatenregeln(): array
    {
        return [
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'telefon' => ['sometimes', 'nullable', 'string', 'max:50'],
            'website' => ['sometimes', 'nullable', 'url:http,https', 'max:255'],
            'ansprechpartner' => ['sometimes', 'nullable', 'string', 'max:255'],
            'strasse' => ['sometimes', 'nullable', 'string', 'max:255'],
            'plz' => ['sometimes', 'nullable', 'string', 'max:10'],
            'ort' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ansprache' => ['sometimes', 'nullable', 'string', 'min:3', 'max:2000'],
            'kontakte' => ['sometimes', 'array', 'max:'.self::KONTAKTE_MAX],
            'kontakte.*' => ['array:name,funktion,email,telefon,hauptkontakt,aktiv'],
            'kontakte.*.name' => ['required', 'string', 'min:2', 'max:255'],
            'kontakte.*.funktion' => ['sometimes', 'nullable', 'string', 'max:255'],
            'kontakte.*.email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'kontakte.*.telefon' => ['sometimes', 'nullable', 'string', 'max:50'],
            'kontakte.*.hauptkontakt' => ['sometimes', 'boolean'],
            'kontakte.*.aktiv' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function stammdatenfelder(JsonSchema $schema): array
    {
        return [
            'email' => $schema->string()->max(255)->description('Allgemeine E-Mail-Adresse.'),
            'telefon' => $schema->string()->max(50),
            'website' => $schema->string()->max(255)->description('Mit https://.'),
            'ansprechpartner' => $schema->string()->max(255)->description('Freitext; besser einen Kontakt anlegen.'),
            'strasse' => $schema->string()->max(255),
            'plz' => $schema->string()->max(10),
            'ort' => $schema->string()->max(255),
            'ansprache' => $schema->string()->min(3)->max(2000)
                ->description('Notiz zur Ansprache: wie, wann, worüber, woher der Kontakt kommt. Landet mit Datum in den internen Notizen.'),
            'kontakte' => $schema->array()->max(self::KONTAKTE_MAX)
                ->items($schema->object([
                    'name' => $schema->string()->min(2)->max(255)->required(),
                    'funktion' => $schema->string()->max(255),
                    'email' => $schema->string()->max(255),
                    'telefon' => $schema->string()->max(50),
                    'hauptkontakt' => $schema->boolean(),
                    'aktiv' => $schema->boolean()->description('false blendet einen bestehenden Kontakt aus.'),
                ]))
                ->description('Ansprechpartner. Ein bestehender Kontakt wird über die E-Mail (sonst den Namen) erkannt und ergänzt, sonst neu angelegt.'),
        ];
    }

    /**
     * Die Stammdaten aus der Eingabe, ohne Leerzeichen am Rand; leere Texte
     * werden zu null.
     *
     * @param  array<string, mixed>  $daten
     * @return array<string, ?string>
     */
    private function stammdaten(array $daten): array
    {
        $werte = [];

        foreach (self::STAMMDATEN as $feld) {
            if (array_key_exists($feld, $daten)) {
                $wert = trim((string) $daten[$feld]);
                $werte[$feld] = $wert === '' ? null : $wert;
            }
        }

        return $werte;
    }

    /**
     * Passt einer der Kontakte auf einen bestehenden mit Kundenzugang? Dann
     * steht hier dessen Name, und es wird nichts gespeichert.
     *
     * @param  array<int, array<string, mixed>>  $kontakte
     */
    private function kontaktMitZugang(Customer $kunde, array $kontakte): ?string
    {
        foreach ($kontakte as $angabe) {
            $vorhanden = $this->bestehenderKontakt($kunde, $angabe);

            if ($vorhanden !== null && $vorhanden->zugang()->exists()) {
                return $vorhanden->name;
            }
        }

        return null;
    }

    /**
     * Kontakte anlegen oder ergänzen.
     *
     * @param  array<int, array<string, mixed>>  $kontakte
     * @return array{angelegt: array<int, string>, geaendert: array<int, string>}
     */
    private function kontakteSichern(Customer $kunde, array $kontakte): array
    {
        $ergebnis = ['angelegt' => [], 'geaendert' => []];

        foreach ($kontakte as $angabe) {
            $werte = ['name' => trim($angabe['name'])];

            foreach (['funktion', 'email', 'telefon'] as $feld) {
                if (array_key_exists($feld, $angabe)) {
                    $wert = trim((string) $angabe[$feld]);
                    $werte[$feld] = $wert === '' ? null : $wert;
                }
            }

            foreach (['hauptkontakt', 'aktiv'] as $feld) {
                if (array_key_exists($feld, $angabe)) {
                    $werte[$feld] = (bool) $angabe[$feld];
                }
            }

            // Ein Hauptkontakt je Kunde: wer neu einer wird, löst den alten ab.
            if (($werte['hauptkontakt'] ?? false) === true) {
                $kunde->kontakte()->update(['hauptkontakt' => false]);
            }

            $vorhanden = $this->bestehenderKontakt($kunde, $angabe);

            if ($vorhanden === null) {
                $kunde->kontakte()->create($werte);
                $ergebnis['angelegt'][] = $werte['name'];
            } else {
                $vorhanden->update($werte);
                $ergebnis['geaendert'][] = $vorhanden->name;
            }
        }

        return $ergebnis;
    }

    /** @param  array<string, mixed>  $angabe */
    private function bestehenderKontakt(Customer $kunde, array $angabe): ?Kontakt
    {
        $email = Str::lower(trim((string) ($angabe['email'] ?? '')));

        if ($email !== '') {
            $treffer = $kunde->kontakte()->whereRaw('lower(email) = ?', [$email])->first();

            if ($treffer !== null) {
                return $treffer;
            }
        }

        return $kunde->kontakte()->whereRaw('lower(name) = ?', [Str::lower(trim((string) $angabe['name']))])->first();
    }

    /**
     * Die Notiz zur Ansprache: mit Datum und Absender unten an die internen
     * Notizen gehängt. Ersetzt wird nie; was dort steht, hat Nils von Hand
     * geschrieben.
     */
    private function anspracheVermerken(Customer $kunde, string $text): void
    {
        $zeile = now()->format('d.m.Y').' Ansprache ('.Stellvertretung::anzeige(Stellvertretung::quelle(), Stellvertretung::nutzer()?->name ?? '').'): '.trim($text);

        $kunde->notizen = filled($kunde->notizen) ? rtrim($kunde->notizen)."\n\n".$zeile : $zeile;
    }

    /** @return array<int, array<string, mixed>> */
    private function kontakteDarstellen(Customer $kunde): array
    {
        return $kunde->kontakte()->inReihenfolge()->get()->map(fn (Kontakt $k) => [
            'name' => $k->name,
            'funktion' => $k->funktion,
            'email' => $k->email,
            'telefon' => $k->telefon,
            'hauptkontakt' => (bool) $k->hauptkontakt,
            'aktiv' => (bool) $k->aktiv,
        ])->all();
    }
}
