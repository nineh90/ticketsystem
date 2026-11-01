<?php

namespace App\Policies;

use App\Models\Attachment;
use App\Models\User;

/**
 * Anhänge erben die Rechte ihres Tickets.
 *
 * Wer das Ticket sehen darf, sieht auch dessen Anhänge — und wer es nicht
 * darf, kommt auch über die Ausliefer-Route nicht an die Datei. Das ist der
 * ganze Grund, warum die Dateien nicht im öffentlichen Ordner liegen.
 *
 * Eine Datei an einem Kommentar erbt die Rechte des Kommentars, damit der Kunde
 * die Datei einer internen Notiz auch nicht über die Adresse bekommt (NID-39).
 */
class AttachmentPolicy
{
    public function view(User $user, Attachment $anhang): bool
    {
        return $user->can('view', $anhang->comment ?? $anhang->ticket);
    }

    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Eigene Uploads, sonst nur der Admin.
     *
     * Kunden nicht bei Dateien an Kommentaren: die gehören zum Verlauf, und
     * aus dem verschwindet für sie nichts (siehe CommentPolicy).
     */
    public function delete(User $user, Attachment $anhang): bool
    {
        if ($user->istKunde() && $anhang->comment_id !== null) {
            return false;
        }

        return $user->istAdmin() || $user->is($anhang->hochgeladenVon);
    }
}
