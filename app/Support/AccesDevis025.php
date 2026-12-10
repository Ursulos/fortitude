<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/** Droits des devis : mêmes règles que le module commercial (direction, commercial, accès groupe complet). */
final class AccesDevis025
{
    public static function voir(User $user): bool
    {
        return AccesCommercial::voir($user);
    }

    public static function ecrire(User $user): bool
    {
        return AccesCommercial::ecrire($user);
    }

    /** Vue consolidée du pipeline de toutes les sociétés : accès groupe uniquement. */
    public static function consulterGroupe(?User $user): bool
    {
        return AccesGroupe017::consulter($user);
    }
}
