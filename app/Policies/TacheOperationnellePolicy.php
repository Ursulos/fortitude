<?php
declare(strict_types=1);

namespace App\Policies;

use App\Models\TacheOperationnelle;
use App\Models\User;
use App\Support\AccesTravail018;

final class TacheOperationnellePolicy
{
    public function viewAny(User $user): bool
    {
        return AccesTravail018::voir($user);
    }

    public function view(User $user, TacheOperationnelle $tache): bool
    {
        return AccesTravail018::peutVoir($user, $tache);
    }

    public function create(User $user): bool
    {
        return AccesTravail018::ecrire($user);
    }

    public function update(User $user, TacheOperationnelle $tache): bool
    {
        return AccesTravail018::peutChangerStatut($user, $tache);
    }
}
