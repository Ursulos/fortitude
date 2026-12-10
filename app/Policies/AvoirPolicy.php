<?php
declare(strict_types=1);

namespace App\Policies;

use App\Models\Avoir;
use App\Models\User;
use App\Support\AccesComptable;
use App\Support\SocieteActive;

final class AvoirPolicy
{
    public function viewAny(User $user): bool
    {
        return AccesComptable::voir($user);
    }

    public function view(User $user, Avoir $piece): bool
    {
        return AccesComptable::voir($user)
            && (int) $piece->societe_id === SocieteActive::id($user);
    }

    public function create(User $user): bool
    {
        return AccesComptable::ecrire($user);
    }
}
