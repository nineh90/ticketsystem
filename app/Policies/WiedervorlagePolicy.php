<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Wiedervorlage;

/**
 * Wiedervorlagen sind unsere Merkzettel. Für Kunden gibt es hier nichts.
 */
class WiedervorlagePolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->istKunde();
    }

    public function view(User $user, Wiedervorlage $wv): bool
    {
        return ! $user->istKunde() && $user->can('view', $wv->customer);
    }

    public function create(User $user): bool
    {
        return ! $user->istKunde();
    }

    public function update(User $user, Wiedervorlage $wv): bool
    {
        return $this->view($user, $wv);
    }

    public function delete(User $user, Wiedervorlage $wv): bool
    {
        return $this->view($user, $wv);
    }
}
