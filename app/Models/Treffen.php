<?php

namespace App\Models;

use App\Enums\Erinnerung;
use App\Enums\Quelle;
use App\Observers\TreffenObserver;
use App\Support\Stellvertretung;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Ein Treffen mit einem Kunden.
 *
 * Der Einzahl-Plural ist Absicht: "ein Treffen", "zwei Treffen". Die Tabelle
 * heißt genauso, deshalb steht $table hier ausdrücklich — Laravel würde
 * sonst "treffens" bilden.
 */
#[ObservedBy(TreffenObserver::class)]
#[Fillable([
    'customer_id', 'project_id', 'erstellt_von', 'titel', 'notiz',
    'beginnt_am', 'dauer_minuten', 'url', 'kunden_sichtbar', 'abgesagt_at',
])]
class Treffen extends Model
{
    use HasFactory;

    protected $table = 'treffen';

    /**
     * Der sichere Ausgangszustand am Objekt, nicht nur als Spaltenvorgabe —
     * dieselbe Überlegung wie beim Dokument: wer über Tinker oder eine
     * spätere Schnittstelle ein Treffen anlegt und den Schalter vergisst,
     * lädt niemanden versehentlich ein.
     */
    protected $attributes = [
        'kunden_sichtbar' => false,
        'dauer_minuten' => 30,
    ];

    protected function casts(): array
    {
        return [
            'beginnt_am' => 'datetime',
            'abgesagt_at' => 'datetime',
            // Wann welche Erinnerung raus ist. Bewusst nicht in der
            // Fillable-Liste: gesetzt werden die beiden allein vom Planer
            // (Console\Commands\TreffenErinnern) und beim Verschieben
            // zurückgenommen (TreffenObserver). Über ein Formularfeld
            // wären sie versehentlich zu setzen — und ein Treffen, an das
            // laut Datenbank schon erinnert wurde, meldet sich nie wieder.
            'erinnert_24h_at' => 'datetime',
            'erinnert_1h_at' => 'datetime',
            'kunden_sichtbar' => 'boolean',
            'dauer_minuten' => 'integer',
            'quelle' => Quelle::class,
        ];
    }

    protected static function booted(): void
    {
        // Legt Sunny das Treffen für jemanden an, steht das daran — siehe
        // Support\Stellvertretung.
        static::creating(function (Treffen $treffen) {
            $treffen->quelle ??= Stellvertretung::quelle();
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function erstellerIn(): BelongsTo
    {
        return $this->belongsTo(User::class, 'erstellt_von');
    }

    /**
     * Wer von uns dabei ist.
     *
     * Der Kunde steht hier bewusst nicht drin — er hängt über customer_id am
     * Treffen und ist der Grund dafür. Zwei Wahrheiten darüber, wer
     * eingeladen ist, wären eine zu viel.
     */
    public function crew(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'treffen_user')->withTimestamps();
    }

    public function endetAm(): Carbon
    {
        return $this->beginnt_am->copy()->addMinutes($this->dauer_minuten);
    }

    public function istAbgesagt(): bool
    {
        return $this->abgesagt_at !== null;
    }

    /**
     * Läuft das Treffen gerade?
     *
     * Bestimmt beim Kunden, ob der Knopf "An Bord gehen" hervorgehoben ist.
     * Eine Viertelstunde Vorlauf, weil niemand auf die Sekunde erscheint —
     * und weil ein Knopf, der erst um Punkt vierzehn Uhr angeht, genau dann
     * fehlt, wenn jemand pünktlich sein will.
     */
    public function laeuft(): bool
    {
        if ($this->istAbgesagt()) {
            return false;
        }

        return now()->between(
            $this->beginnt_am->copy()->subMinutes(15),
            $this->endetAm(),
        );
    }

    /**
     * Ist das Treffen vorbei?
     *
     * Nach dem Ende, nicht nach dem Beginn: ein Treffen um vierzehn Uhr ist
     * um Viertel nach nicht vergangen, sondern mittendrin.
     */
    public function istVorbei(): bool
    {
        return $this->endetAm()->isPast();
    }

    /** Das nächste zuerst — für alle Listen, die nach vorne schauen. */
    public function scopeAlsNaechstes(Builder $query): Builder
    {
        return $query->orderBy('beginnt_am');
    }

    /**
     * Was noch bevorsteht.
     *
     * Gemessen am Ende und nicht am Beginn, aus demselben Grund wie oben:
     * ein laufendes Treffen soll nicht aus der Liste fallen, während man
     * darin sitzt.
     */
    public function scopeBevorstehend(Builder $query): Builder
    {
        return $query->where(
            fn (Builder $q) => $q->whereRaw(
                "beginnt_am + (dauer_minuten * interval '1 minute') >= ?",
                [now()],
            ),
        );
    }

    public function scopeKundenSichtbar(Builder $query): Builder
    {
        return $query->where('kunden_sichtbar', true);
    }

    public function scopeNichtAbgesagt(Builder $query): Builder
    {
        return $query->whereNull('abgesagt_at');
    }

    /**
     * Was noch ansteht und für diese Stufe noch keine Erinnerung bekommen hat.
     *
     * Bewusst ohne die Frage, ob sich die Erinnerung lohnt — das entscheidet
     * die Stufe selbst (Erinnerung::lohntSich). Hier steht nur, was überhaupt
     * in Frage kommt: nicht abgesagt, noch nicht gewesen, noch nicht
     * gestempelt.
     *
     * "Noch nicht gewesen" meint den Beginn und nicht das Ende: an ein
     * Treffen, das schon läuft, erinnert man niemanden mehr.
     */
    public function scopeZuErinnern(Builder $query, Erinnerung $stufe): Builder
    {
        return $query
            ->nichtAbgesagt()
            ->whereNull($stufe->spalte())
            ->where('beginnt_am', '>', now())
            ->where('beginnt_am', '<=', now()->addMinutes($stufe->vorlaufMinuten()));
    }

    /** Ein Termin, der nur uns betrifft — Team-Besprechung, Retro, Planung. */
    public function istIntern(): bool
    {
        return $this->customer_id === null;
    }

    /**
     * Wer welches Treffen sieht.
     *
     * Dieselbe Regel wie überall sonst, an genau einer Stelle je Modell.
     * Drei Fälle:
     *
     * - **Kundenzugang:** seine freigegebenen Treffen. Interne Termine haben
     *   keine customer_id, fallen also von selbst heraus — der Vergleich
     *   trifft auf null nie zu.
     * - **Administrator:** alles, wie überall.
     * - **Mitarbeiter:** die Treffen seiner Kunden, dazu jedes interne, bei
     *   dem er selbst in der Crew steht. Ohne den zweiten Teil wäre eine
     *   Team-Besprechung für ihn unsichtbar, obwohl er darin sitzt.
     *
     * Ein abgesagtes Treffen bleibt drin: der Kunde soll die Absage sehen
     * und nicht bloß ein verschwundenes Treffen.
     */
    public function scopeSichtbarFuer(Builder $query, User $nutzer): Builder
    {
        if ($nutzer->istKunde()) {
            return $query
                ->kundenSichtbar()
                ->where('customer_id', $nutzer->customer_id);
        }

        if ($nutzer->istAdmin()) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->whereHas('customer', fn (Builder $k) => $k->sichtbarFuer($nutzer))
            ->orWhere(fn (Builder $i) => $i
                ->whereNull('customer_id')
                ->whereHas('crew', fn (Builder $c) => $c->whereKey($nutzer->getKey()))));
    }
}
