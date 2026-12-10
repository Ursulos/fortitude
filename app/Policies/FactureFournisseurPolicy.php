<?php
declare(strict_types=1);

namespace App\Policies;

use App\Models\FactureFournisseur;
use App\Models\User;
use App\Support\AccesComptable;
use App\Support\SocieteActive;

final class FactureFournisseurPolicy
{
    public function viewAny(User $user): bool
    {
        return AccesComptable::voir($user);
    }

    public function view(User $user, FactureFournisseur $facture): bool
    {
        return AccesComptable::voir($user)
            && (int) $facture->societe_id === SocieteActive::id($user);
    }

    public function create(User $user): bool
    {
        return AccesComptable::ecrire($user);
    }

    public function payer(User $user, FactureFournisseur $facture): bool
    {
        return AccesComptable::ecrire($user)
            && (int) $facture->societe_id === SocieteActive::id($user);
    }
}
