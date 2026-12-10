<?php
declare(strict_types=1);

namespace App\Policies;

use App\Models\PrevisionTresorerie;
use App\Models\User;
use App\Support\AccesTresorerie;
use App\Support\SocieteActive;

final class PrevisionTresoreriePolicy
{
    public function viewAny(User $user): bool
    {
        return AccesTresorerie::voir($user);
    }

    public function view(User $user, PrevisionTresorerie $prevision): bool
    {
        return $this->viewAny($user)
            && (int) $prevision->societe_id === SocieteActive::id($user);
    }

    public function create(User $user): bool
    {
        return AccesTresorerie::ecrire($user);
    }

    public function update(User $user, PrevisionTresorerie $prevision): bool
    {
        return $this->create($user)
            && (int) $prevision->societe_id === SocieteActive::id($user);
    }
}
