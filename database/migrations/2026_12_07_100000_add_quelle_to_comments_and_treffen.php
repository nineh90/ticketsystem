<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wer einen Kommentar oder ein Treffen stellvertretend angelegt hat — heute
 * nur Sunny (siehe docs/sunny.md).
 *
 * Leer heißt: ein Mensch selbst, wie bisher. user_id bzw. erstellt_von
 * zeigen weiter auf den Menschen, für den gehandelt wurde; diese Spalte sagt
 * nur, dass es nicht seine eigenen Finger waren. Im Gespräch steht dann
 * "Sunny (für Nils)".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->string('quelle', 20)->nullable();
        });

        Schema::table('treffen', function (Blueprint $table) {
            $table->string('quelle', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->dropColumn('quelle');
        });

        Schema::table('treffen', function (Blueprint $table) {
            $table->dropColumn('quelle');
        });
    }
};
