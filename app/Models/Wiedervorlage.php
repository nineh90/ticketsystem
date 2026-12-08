<?php

namespace App\Models;

use App\Enums\Quelle;
use App\Support\Stellvertretung;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Eine Wiedervorlage: zu einem Datum an etwas erinnert werden, statt es im
 * Kopf zu behalten.
 *
 * Erinnert wird ohne eigene Mail: fällige Wiedervorlagen stehen auf der
 * Wache und in Sunnys Übersicht (Tagesbriefing). Eine weitere Meldung wäre
 * die dritte Stelle für dieselbe Sache.
 *
 * Kunden sehen hiervon nichts, in keiner Richtung (WiedervorlagePolicy,
 * scopeSichtbarFuer). Es gibt keinen Observer und keine Meldung: auch nach
 * innen nicht, denn wer sie anlegt, ist der, der erinnert werden will.
 */
#[Fillable(['customer_id', 'ticket_id', 'datum', 'notiz', 'link', 'erstellt_von'])]
class Wiedervorlage extends Model
{
    use HasFactory;

    protected $table = 'wiedervorlagen';

    protected function casts(): array
    {
        return [
            'datum' => 'date',
            // Bewusst nicht in der Fillable-Liste: erledigt wird über
            // erledigen(), damit Datum, Person und Verlauf zusammen
            // entstehen.
            'erledigt_at' => 'datetime',
            'quelle' => Quelle::class,
        ];
    }

    protected static function booted(): void
    {
        // Legt Sunny sie für jemanden an, steht das daran (Stellvertretung).
        static::creating(function (Wiedervorlage $wv) {
            $wv->quelle ??= Stellvertretung::quelle();
            $wv->erstellt_von ??= Stellvertretung::nutzer()?->getKey() ?? auth()->id();

            // Am Ticket hängt der Kunde des Tickets, nicht ein anderer.
            if ($wv->ticket_id !== null) {
                $wv->customer_id = Ticket::query()->whereKey($wv->ticket_id)->value('customer_id') ?? $wv->customer_id;
            }
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function ticket(): BelongsTo
    {
        // Auch wenn das Ticket archiviert ist: der Kommentar, die Datei oder
        // die Buchung gehört weiter dazu (Sichtbarkeit regelt die TicketPolicy).
        return $this->belongsTo(Ticket::class)->withoutGlobalScope('archiv');
    }

    public function erstellerIn(): BelongsTo
    {
        return $this->belongsTo(User::class, 'erstellt_von');
    }

    public function erlediger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'erledigt_von');
    }

    public function istErledigt(): bool
    {
        return $this->erledigt_at !== null;
    }

    /** Offen und heute oder früher dran. */
    public function istFaellig(): bool
    {
        return ! $this->istErledigt() && $this->datum->lte(today());
    }

    public function istUeberfaellig(): bool
    {
        return ! $this->istErledigt() && $this->datum->lt(today());
    }

    public function erledigen(User $wer, ?string $notiz = null): void
    {
        $this->erledigt_at = now();
        $this->erledigt_von = $wer->getKey();
        $this->vermerken('erledigt', $wer, $notiz);
        $this->save();
    }

    /** Zurück auf offen — wenn das Erledigen ein Fehlgriff war. */
    public function wiederOeffnen(User $wer): void
    {
        $this->erledigt_at = null;
        $this->erledigt_von = null;
        $this->vermerken('wieder geöffnet', $wer);
        $this->save();
    }

    public function verschieben(Carbon $datum, User $wer, ?string $notiz = null): void
    {
        $alt = $this->datum->format('d.m.Y');
        $this->datum = $datum;
        $this->vermerken("verschoben von {$alt} auf {$datum->format('d.m.Y')}", $wer, $notiz);
        $this->save();
    }

    /** Eine Zeile im Verlauf: "08.12.2026 erledigt (Sunny für Nils): Förderung bewilligt". */
    private function vermerken(string $was, User $wer, ?string $notiz = null): void
    {
        $quelle = Stellvertretung::quelle();
        $von = $quelle !== null ? Stellvertretung::anzeige($quelle, $wer->name) : $wer->name;

        $zeile = now()->format('d.m.Y').' '.$was.' ('.$von.')'.(filled($notiz) ? ': '.trim($notiz) : '');

        $this->verlauf = trim(implode("\n", array_filter([$this->verlauf, $zeile])));
    }

    public function scopeOffen(Builder $query): Builder
    {
        return $query->whereNull('erledigt_at');
    }

    public function scopeErledigt(Builder $query): Builder
    {
        return $query->whereNotNull('erledigt_at');
    }

    public function scopeFaellig(Builder $query): Builder
    {
        return $query->offen()->whereDate('datum', '<=', today());
    }

    /** Offene vor erledigten, darin das früheste Datum zuerst. */
    public function scopeNachDringlichkeit(Builder $query): Builder
    {
        return $query
            ->orderByRaw('erledigt_at is not null')
            ->orderBy('datum')
            ->orderBy('id');
    }

    /**
     * Wer was sieht: Kunden nichts, Administratoren alles, alle anderen die
     * Wiedervorlagen der Kunden, die sie betreuen.
     */
    public function scopeSichtbarFuer(Builder $query, User $nutzer): Builder
    {
        if ($nutzer->istKunde()) {
            return $query->whereRaw('1 = 0');
        }

        if ($nutzer->istAdmin()) {
            return $query;
        }

        return $query->whereHas('customer', fn (Builder $k) => $k->sichtbarFuer($nutzer));
    }
}
