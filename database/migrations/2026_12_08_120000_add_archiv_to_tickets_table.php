<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Archivieren statt löschen (NID-65, Schritt 7).
 *
 * Ein archiviertes Ticket verschwindet aus allen Listen, Zahlen und dem
 * Kundenbereich (globaler Scope in Ticket), bleibt aber mit Kommentaren,
 * Anhängen und Zeiten erhalten und lässt sich im Deck zurückholen. Bewusst
 * nicht SoftDeletes: "Löschen" im Deck soll weiter löschen und nicht still
 * etwas anderes tun.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->timestamp('archiviert_at')->nullable()->index();
            $table->foreignId('archiviert_von')->nullable()->constrained('users')->nullOnDelete();
            $table->string('archiv_grund', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('archiviert_von');
            $table->dropColumn(['archiviert_at', 'archiv_grund']);
        });
    }
};
