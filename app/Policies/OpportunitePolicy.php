<?php
declare(strict_types=1);
namespace App\Policies;
use App\Models\Opportunite;
use App\Models\User;
use App\Support\AccesCommercial;
use App\Support\SocieteActive;
final class OpportunitePolicy
{
    public function viewAny(User $user): bool { return AccesCommercial::voir($user); }
    public function view(User $user, Opportunite $element): bool
    {
        return $this->viewAny($user) && (int) $element->societe_id === SocieteActive::id($user);
    }
    public function create(User $user): bool { return AccesCommercial::ecrire($user); }
    public function update(User $user, Opportunite $element): bool
    {
        return $this->create($user) && (int) $element->societe_id === SocieteActive::id($user);
    }
}
