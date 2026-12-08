<?php

namespace App\Models;

use App\Enums\Quelle;
use App\Observers\CommentObserver;
use App\Support\Stellvertretung;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['ticket_id', 'user_id', 'body', 'ist_intern', 'frage_an', 'beantwortet_at'])]
#[ObservedBy(CommentObserver::class)]
class Comment extends Model
{
    use HasFactory;

    /**
     * Intern, bis ausdrücklich anders gesagt. Sobald Kunden ihre Tickets
     * sehen können, entscheidet dieses Flag darüber, was sie zu lesen
     * bekommen — ein vergessener Wert darf dann keine interne Notiz
     * freigeben.
     */
    protected $attributes = [
        'ist_intern' => true,
    ];

    protected static function booted(): void
    {
        // Einzeln statt über den Fremdschlüssel: nur so läuft
        // Attachment::booted() und nimmt die Datei von der Platte mit.
        static::deleting(function (Comment $kommentar) {
            $kommentar->anhaenge->each->delete();
        });

        // Schreibt Sunny für jemanden, steht das am Kommentar. Am Modell und
        // nicht im Werkzeug, damit kein Weg es vergisst.
        static::creating(function (Comment $kommentar) {
            $kommentar->quelle ??= Stellvertretung::quelle();
        });
    }

    /** "Sunny (für Nils)" oder einfach der Name. */
    public function autorAnzeige(): string
    {
        // Eine Mail vom Kunden (POST /api/v1/mails) hat keinen Zugang dahinter.
        if ($this->mail_message_id !== null) {
            return $this->mail_von ?? 'Mail';
        }

        $name = $this->autor?->name;

        if ($this->quelle !== null) {
            return Stellvertretung::anzeige($this->quelle, $name);
        }

        return $name ?? 'Gelöschter Zugang';
    }

    protected function casts(): array
    {
        return [
            'ist_intern' => 'boolean',
            'beantwortet_at' => 'datetime',
            'quelle' => Quelle::class,
            // Entwurf einer Antwort an den Kunden (NID-65). Nicht fillable:
            // gesetzt wird es nur über alsEntwurf() und freigeben().
            'wartet_auf_freigabe' => 'boolean',
            'freigegeben_at' => 'datetime',
        ];
    }

    public function ticket(): BelongsTo
    {
        // Auch wenn das Ticket archiviert ist: der Kommentar, die Datei oder
        // die Buchung gehört weiter dazu (Sichtbarkeit regelt die TicketPolicy).
        return $this->belongsTo(Ticket::class)->withoutGlobalScope('archiv');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Bilder und PDFs zum Kommentar (NID-39). */
    public function anhaenge(): HasMany
    {
        return $this->hasMany(Attachment::class)->orderBy('id');
    }

    /** An wen sich der Kommentar als Frage richtet — siehe NID-36. */
    public function gefragt(): BelongsTo
    {
        return $this->belongsTo(User::class, 'frage_an');
    }

    public function istOffeneFrage(): bool
    {
        return $this->frage_an !== null && $this->beantwortet_at === null;
    }

    public function scopeOffeneFragen(Builder $query): Builder
    {
        return $query->whereNotNull('frage_an')->whereNull('beantwortet_at');
    }

    public function scopeFuerKunden(Builder $query): Builder
    {
        // Ein Entwurf ist ohnehin intern; die zweite Bedingung ist der Gurt
        // zu diesen Hosenträgern.
        return $query->where('ist_intern', false)->where('wartet_auf_freigabe', false);
    }

    /** Eine Mail vom Kunden, die n8n ins Gespräch gehängt hat. */
    public function istMail(): bool
    {
        return $this->mail_message_id !== null;
    }

    public function istEntwurf(): bool
    {
        return (bool) $this->wartet_auf_freigabe;
    }

    public function scopeWartenAufFreigabe(Builder $query): Builder
    {
        return $query->where('wartet_auf_freigabe', true);
    }

    public function freigeber(): BelongsTo
    {
        return $this->belongsTo(User::class, 'freigegeben_von');
    }

    /**
     * Einen Entwurf für den Kunden anlegen: bis zur Freigabe intern.
     *
     * @param  array<string, mixed>  $werte
     */
    public static function alsEntwurf(array $werte): self
    {
        $kommentar = new self($werte);
        $kommentar->ist_intern = true;
        $kommentar->wartet_auf_freigabe = true;
        $kommentar->save();

        return $kommentar;
    }

    /**
     * Den Entwurf freigeben: ab jetzt sieht ihn der Kunde, und er wird
     * benachrichtigt wie bei jeder anderen Antwort.
     *
     * Der Zeitpunkt springt auf jetzt, damit die Antwort im Gespräch dort
     * steht, wo der Kunde sie zu lesen bekommt, und nicht vor Beiträgen, die
     * er schon kennt.
     */
    public function freigeben(User $wer): void
    {
        if (! $this->istEntwurf()) {
            throw new \LogicException('Nur Entwürfe lassen sich freigeben.');
        }

        $this->forceFill([
            'ist_intern' => false,
            'wartet_auf_freigabe' => false,
            'freigegeben_at' => now(),
            'freigegeben_von' => $wer->getKey(),
            'created_at' => now(),
        ])->save();

        app(CommentObserver::class)->kundenMelden($this);
    }
}
