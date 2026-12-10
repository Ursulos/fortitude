<?php
declare(strict_types=1);
namespace App\Policies;
use App\Models\ContratClient;
use App\Models\User;
use App\Support\AccesCommercial;
use App\Support\SocieteActive;
final class ContratClientPolicy
{
    public function viewAny(User $user): bool { return AccesCommercial::voir($user); }
    public function view(User $user, ContratClient $contrat): bool
    {
        return $this->viewAny($user) && (int) $contrat->societe_id === SocieteActive::id($user);
    }
    public function create(User $user): bool { return AccesCommercial::ecrire($user); }
    public function update(User $user, ContratClient $contrat): bool
    {
        return $this->create($user) && (int) $contrat->societe_id === SocieteActive::id($user);
    }
}
