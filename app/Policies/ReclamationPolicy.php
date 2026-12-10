<?php
declare(strict_types=1);

namespace App\Policies;

use App\Models\Reclamation;
use App\Models\User;
use App\Support\AccesRecouvrement;
use App\Support\SocieteActive;

final class ReclamationPolicy
{
    public function viewAny(User $user): bool
    {
        return AccesRecouvrement::voir($user);
    }

    public function view(User $user, Reclamation $reclamation): bool
    {
        return AccesRecouvrement::voir($user)
            && (int) $reclamation->societe_id === SocieteActive::id($user);
    }

    public function create(User $user): bool
    {
        return AccesRecouvrement::ecrire($user);
    }

    public function update(User $user, Reclamation $reclamation): bool
    {
        return AccesRecouvrement::ecrire($user)
            && (int) $reclamation->societe_id === SocieteActive::id($user);
    }

    public function ajouterEchange(User $user, Reclamation $reclamation): bool
    {
        return $this->update($user, $reclamation);
    }
}
