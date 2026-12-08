<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wiedervorlagen: "am 15.01. bei Kein Einzelfall wegen AN-269 nachfassen".
 *
 * Hängt immer an einem Kunden, optional zusätzlich an einem seiner Tickets.
 * Angebote liegen in sevDesk und nicht im Deck; deshalb gibt es ein Feld für
 * den Link dorthin statt eines Verweises auf ein Dokument.
 *
 * Nur intern. Kunden sehen Wiedervorlagen nie.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wiedervorlagen', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            // Wird das Ticket gelöscht, bleibt die Wiedervorlage beim Kunden
            // stehen: das Nachfassen ist damit nicht erledigt.
            $table->foreignId('ticket_id')->nullable()->constrained()->nullOnDelete();

            $table->date('datum');
            $table->string('notiz');
            $table->string('link', 500)->nullable();

            // Verschoben, erledigt, mit Datum und Grund — eine Zeile je
            // Vorgang. Damit bleibt die Geschichte, ohne eine zweite Tabelle.
            $table->text('verlauf')->nullable();

            $table->timestamp('erledigt_at')->nullable();
            $table->foreignId('erledigt_von')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('erstellt_von')->nullable()->constrained('users')->nullOnDelete();
            $table->string('quelle', 20)->nullable();

            $table->timestamps();

            $table->index(['erledigt_at', 'datum']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wiedervorlagen');
    }
};
