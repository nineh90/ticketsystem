<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kundenmails als Ticket (POST /api/v1/mails).
 *
 * Am Ticket: der Gmail-Verlauf, zu dem es gehört, und der Link in Gmail.
 * Die erste Mail steht in der Beschreibung, ihre message_id wie bisher in
 * external_ref. Jede weitere Mail im selben Verlauf wird ein Eintrag im
 * Gespräch (comments) mit eigener message_id, Absender und Link; eindeutig,
 * damit eine wiederholte Zustellung nichts doppelt anlegt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->string('mail_thread_id')->nullable()->index();
            $table->string('gmail_link', 1000)->nullable();
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->string('mail_message_id')->nullable()->unique();
            $table->string('mail_von')->nullable();
            $table->string('mail_link', 1000)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->dropUnique(['mail_message_id']);
            $table->dropColumn(['mail_message_id', 'mail_von', 'mail_link']);
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex(['mail_thread_id']);
            $table->dropColumn(['mail_thread_id', 'gmail_link']);
        });
    }
};
