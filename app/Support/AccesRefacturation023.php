<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/** La refacturation interne touche deux sociétés : réservée à la direction groupe. */
final class AccesRefacturation023
{
    public static function consulter(?User $user): bool
    {
        return AccesGroupe017::consulter($user);
    }

    public static function administrer(?User $user): bool
    {
        return AccesGroupe017::administrer($user);
    }
}
