<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Die Seite, um die es im Ticket geht (NID-41).
 *
 * Freitext statt reiner Adresse: ein Kunde schreibt auch mal nur "Startseite".
 * Die Länge reicht für lange Adressen samt Parametern.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->string('seite', 2048)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('seite');
        });
    }
};
