<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wer eine Zeit stellvertretend gestartet oder gebucht hat — heute nur
 * Sunny (NID-65, siehe docs/sunny.md).
 *
 * Dieselbe Bedeutung wie bei Kommentaren und Treffen: leer heißt, ein Mensch
 * selbst. user_id zeigt weiter auf den Menschen, für den gehandelt wurde.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_entries', function (Blueprint $table) {
            $table->string('quelle', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('time_entries', function (Blueprint $table) {
            $table->dropColumn('quelle');
        });
    }
};
