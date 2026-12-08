<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Antworten an den Kunden als Entwurf (NID-65, Schritt 8).
 *
 * Ein Entwurf ist bis zur Freigabe eine interne Notiz (ist_intern = true)
 * mit wartet_auf_freigabe = true. So behandelt ihn jede bestehende Stelle
 * als intern, auch eine, die das neue Feld nicht kennt: er kann nicht
 * versehentlich beim Kunden landen. Erst Comment::freigeben() macht ihn
 * sichtbar und meldet ihn dem Kunden.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->boolean('wartet_auf_freigabe')->default(false)->index();
            $table->timestamp('freigegeben_at')->nullable();
            $table->foreignId('freigegeben_von')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('freigegeben_von');
            $table->dropColumn(['wartet_auf_freigabe', 'freigegeben_at']);
        });
    }
};
