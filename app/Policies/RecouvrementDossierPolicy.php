<?php
declare(strict_types=1);

namespace App\Policies;

use App\Models\Client;
use App\Models\RecouvrementDossier;
use App\Models\User;
use App\Support\AccesRecouvrement;
use App\Support\SocieteActive;

final class RecouvrementDossierPolicy
{
    public function viewAny(User $user): bool
    {
        return AccesRecouvrement::voir($user);
    }

    public function view(User $user, RecouvrementDossier $dossier): bool
    {
        return AccesRecouvrement::voir($user)
            && (int) $dossier->societe_id === SocieteActive::id($user);
    }

    public function create(User $user): bool
    {
        return AccesRecouvrement::ecrire($user);
    }

    public function update(User $user, RecouvrementDossier $dossier): bool
    {
        return AccesRecouvrement::ecrire($user)
            && (int) $dossier->societe_id === SocieteActive::id($user);
    }
}
