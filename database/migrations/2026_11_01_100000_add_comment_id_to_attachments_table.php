<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dateien an Kommentaren (NID-39).
 *
 * Eine Spalte an den vorhandenen Anhängen statt einer zweiten Tabelle: Ablage,
 * Auslieferung und Rechte sind dieselben, und der Reiter "Anhänge" zeigt
 * weiter alles, was am Ticket hängt.
 *
 * Leer heißt: hängt am Ticket selbst, so wie alle Anhänge bisher. Gefüllt
 * heißt: gehört zu diesem Kommentar und ist so sichtbar wie er — die Datei
 * einer internen Notiz sieht der Kunde nicht.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->foreignId('comment_id')->nullable()->index()->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attachments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('comment_id');
        });
    }
};
