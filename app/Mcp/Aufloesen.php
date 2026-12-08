<?php

namespace App\Mcp;

use App\Enums\Rolle;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\TicketStatus;
use App\Models\Treffen;
use App\Models\User;
use App\Models\Wiedervorlage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Aus einem gesprochenen Namen wird ein Datensatz — oder eine Rückfrage.
 *
 * Sunny bekommt "leg ein Ticket für Ricarda an", nicht "customer_id 7". Die
 * Regel ist überall dieselbe: erst genau (Kürzel, Slug, Name, Adresse), dann
 * ungefähr (enthält). Bleibt genau ein Treffer, gilt er. Bleiben mehrere,
 * kommt die Liste zurück, und Sunny fragt nach. Geraten wird nie: ein Ticket
 * beim falschen Kunden ist schlimmer als eine Rückfrage.
 *
 * Gesucht wird immer nur in dem, was der handelnde Nutzer sehen darf.
 */
class Aufloesen
{
    /**
     * @return Customer|Collection<int, Customer> ein Treffer oder die Kandidaten (leer = keiner)
     */
    public static function kunde(string $angabe, User $nutzer): Customer|Collection
    {
        $angabe = trim($angabe);
        $basis = fn () => Customer::query()->sichtbarFuer($nutzer);

        if (ctype_digit($angabe)) {
            $treffer = $basis()->whereKey((int) $angabe)->first();

            if ($treffer !== null) {
                return $treffer;
            }
        }

        $genau = $basis()
            ->where(fn (Builder $q) => $q
                ->whereRaw('lower(kuerzel) = ?', [mb_strtolower($angabe)])
                ->orWhereRaw('lower(slug) = ?', [mb_strtolower($angabe)])
                ->orWhereRaw('lower(name) = ?', [mb_strtolower($angabe)]))
            ->get();

        if ($genau->count() > 0) {
            return self::einerOderListe($genau);
        }

        $ungefaehr = $basis()
            ->where(fn (Builder $q) => $q
                ->where('name', 'ilike', self::enthaelt($angabe))
                ->orWhere('ansprechpartner', 'ilike', self::enthaelt($angabe))
                // Kontakte: "Ricarda" ist oft die Ansprechpartnerin, nicht
                // der Firmenname.
                ->orWhereHas('kontakte', fn (Builder $k) => $k->where('name', 'ilike', self::enthaelt($angabe))))
            ->orderBy('name')
            ->limit(10)
            ->get();

        return self::einerOderListe($ungefaehr);
    }

    /**
     * @return Project|Collection<int, Project>
     */
    public static function projekt(string $angabe, User $nutzer, ?Customer $kunde = null): Project|Collection
    {
        $angabe = trim($angabe);
        $basis = fn () => Project::query()
            ->sichtbarFuer($nutzer)
            ->with('customer')
            ->when($kunde !== null, fn (Builder $q) => $q->where('customer_id', $kunde->getKey()));

        if (ctype_digit($angabe)) {
            $treffer = $basis()->whereKey((int) $angabe)->first();

            if ($treffer !== null) {
                return $treffer;
            }
        }

        $genau = $basis()
            ->where(fn (Builder $q) => $q
                ->whereRaw('lower(slug) = ?', [mb_strtolower($angabe)])
                ->orWhereRaw('lower(name) = ?', [mb_strtolower($angabe)]))
            ->get();

        if ($genau->count() > 0) {
            return self::einerOderListe($genau);
        }

        return self::einerOderListe(
            $basis()->where('name', 'ilike', self::enthaelt($angabe))->orderBy('name')->limit(10)->get(),
        );
    }

    /**
     * Ein Ticket über seine Kennung ("LDX-5"), seine Adresse im Deck oder
     * seine ID — dieselbe Auflösung wie in der Adresszeile.
     */
    public static function ticket(string $angabe, User $nutzer): ?Ticket
    {
        $angabe = trim($angabe);

        // Eine ganze Adresse: nur der letzte Abschnitt zählt.
        if (str_contains($angabe, '/')) {
            $angabe = basename((string) parse_url($angabe, PHP_URL_PATH));
        }

        if ($angabe === '') {
            return null;
        }

        $abfrage = Ticket::query()->sichtbarFuer($nutzer);

        return (new Ticket)->resolveRouteBindingQuery($abfrage, $angabe)->first();
    }

    /**
     * Ein Treffen über seine ID (aus treffen_auflisten) oder einen Link, der
     * sie enthält (…/treffen/12/kalender).
     *
     * Bewusst nicht über den Titel: "Quartalsgespräch" gibt es bei jedem
     * Kunden, und ein verschobenes falsches Treffen merkt man erst, wenn
     * jemand vor dem leeren Meet sitzt.
     */
    public static function treffen(string $angabe, User $nutzer): ?Treffen
    {
        $angabe = trim($angabe);

        if (preg_match('~/treffen/(\d+)(?:/|$|\?)~', $angabe, $teile)) {
            $angabe = $teile[1];
        }

        if (! ctype_digit($angabe)) {
            return null;
        }

        return Treffen::query()->sichtbarFuer($nutzer)->whereKey((int) $angabe)->first();
    }

    /** Eine Wiedervorlage über ihre ID (aus wiedervorlagen_auflisten). */
    public static function wiedervorlage(string $angabe, User $nutzer): ?Wiedervorlage
    {
        $angabe = trim($angabe);

        if (! ctype_digit($angabe)) {
            return null;
        }

        return Wiedervorlage::query()->sichtbarFuer($nutzer)->whereKey((int) $angabe)->first();
    }

    /**
     * Ein Stadium über Slug oder Namen ("Review", "warten-auf-kunde").
     *
     * @return TicketStatus|Collection<int, TicketStatus>
     */
    public static function stadium(string $angabe): TicketStatus|Collection
    {
        $angabe = mb_strtolower(trim($angabe));

        $genau = TicketStatus::query()
            ->where(fn (Builder $q) => $q
                ->whereRaw('lower(slug) = ?', [$angabe])
                ->orWhereRaw('lower(name) = ?', [$angabe]))
            ->get();

        if ($genau->count() > 0) {
            return self::einerOderListe($genau);
        }

        return self::einerOderListe(
            TicketStatus::query()->sortiert()->where('name', 'ilike', self::enthaelt($angabe))->get(),
        );
    }

    /**
     * Jemand aus dem Team, über Adresse oder Namen. "ich" ist der handelnde
     * Nutzer.
     *
     * Nur aktive interne Zugänge: einem Kunden lässt sich kein Ticket
     * zuweisen.
     *
     * @return User|Collection<int, User>
     */
    public static function teammitglied(string $angabe, User $nutzer): User|Collection
    {
        $angabe = trim($angabe);

        if (in_array(mb_strtolower($angabe), ['ich', 'mir', 'mich'], true)) {
            return $nutzer;
        }

        $basis = fn () => User::query()
            ->where('aktiv', true)
            ->where('rolle', '!=', Rolle::Kunde->value);

        $genau = $basis()
            ->where(fn (Builder $q) => $q
                ->whereRaw('lower(email) = ?', [mb_strtolower($angabe)])
                ->orWhereRaw('lower(name) = ?', [mb_strtolower($angabe)]))
            ->get();

        if ($genau->count() > 0) {
            return self::einerOderListe($genau);
        }

        return self::einerOderListe(
            $basis()->where('name', 'ilike', self::enthaelt($angabe))->orderBy('name')->limit(10)->get(),
        );
    }

    /**
     * Kandidaten so, wie Sunny sie zur Auswahl vorlegt.
     *
     * @param  Collection<int, Model>  $kandidaten
     * @return list<array<string, mixed>>
     */
    public static function kandidaten(Collection $kandidaten): array
    {
        return $kandidaten->map(fn (Model $m) => match (true) {
            $m instanceof Customer => ['kunde' => $m->name, 'kuerzel' => $m->kuerzel, 'slug' => $m->slug],
            $m instanceof Project => ['projekt' => $m->name, 'slug' => $m->slug, 'kunde' => $m->customer?->name],
            $m instanceof TicketStatus => ['status' => $m->name, 'slug' => $m->slug],
            $m instanceof User => ['name' => $m->name, 'email' => $m->email],
            default => ['id' => $m->getKey()],
        })->values()->all();
    }

    /**
     * @template T of Model
     *
     * @param  Collection<int, T>  $treffer
     * @return T|Collection<int, T>
     */
    private static function einerOderListe(Collection $treffer): Model|Collection
    {
        return $treffer->count() === 1 ? $treffer->first() : $treffer;
    }

    /** Für ILIKE: Platzhalter in der Eingabe gelten wörtlich. */
    public static function enthaelt(string $text): string
    {
        return '%'.addcslashes($text, '%_\\').'%';
    }
}
