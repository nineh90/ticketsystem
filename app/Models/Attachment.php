<?php

namespace App\Models;

use App\Support\Dateigroesse;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

#[Fillable(['ticket_id', 'user_id', 'comment_id', 'pfad', 'dateiname', 'mime', 'groesse'])]
class Attachment extends Model
{
    use HasFactory;

    /** Die Platte, auf der Anhänge liegen — bewusst nicht "public". */
    public const PLATTE = 'local';

    protected static function booted(): void
    {
        // Datei mitlöschen. Ohne das sammeln sich verwaiste Dateien an, die
        // niemand mehr zuordnen kann — und sie enthalten unter Umständen
        // genau die Daten, die eigentlich weg sollten.
        static::deleted(function (Attachment $anhang) {
            Storage::disk(self::PLATTE)->delete($anhang->pfad);
        });
    }

    public function ticket(): BelongsTo
    {
        // Auch wenn das Ticket archiviert ist: der Kommentar, die Datei oder
        // die Buchung gehört weiter dazu (Sichtbarkeit regelt die TicketPolicy).
        return $this->belongsTo(Ticket::class)->withoutGlobalScope('archiv');
    }

    public function hochgeladenVon(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Der Kommentar, zu dem die Datei gehört — leer bei Anhängen am Ticket. */
    public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class);
    }

    /**
     * Was der Kunde sehen darf: Anhänge am Ticket und Dateien an Kommentaren,
     * die er auch lesen darf. Dieselbe Sperre wie Comment::scopeFuerKunden —
     * die Datei einer internen Notiz ist eine interne Notiz (NID-39).
     */
    public function scopeFuerKunden(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query
            ->whereNull('comment_id')
            ->orWhereHas('comment', fn (Builder $kommentar) => $kommentar->fuerKunden()));
    }

    public function istBild(): bool
    {
        return str_starts_with((string) $this->mime, 'image/');
    }

    /**
     * Adresse der geschützten Ausliefer-Route.
     *
     * Für Kundenzugänge die Fassung unter /kunde — beide liefern dasselbe
     * aus, aber nur beim passenden Pfad führt eine abgelaufene Sitzung auch
     * zur richtigen Anmeldeseite (siehe routes/web.php).
     */
    public function url(): string
    {
        return auth()->user()?->istKunde()
            ? route('kunde.anhang.zeigen', $this)
            : route('anhang.zeigen', $this);
    }

    /** Größe als "1,4 MB" statt "1468006". */
    public function groesseLesbar(): string
    {
        return Dateigroesse::lesbar((int) $this->groesse);
    }
}
