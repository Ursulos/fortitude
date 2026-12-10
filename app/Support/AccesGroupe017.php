<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/** Gouvernance groupe : ne jamais confondre direction locale et direction groupe. */
final class AccesGroupe017
{
    public static function consulter(?User $user): bool
    {
        return $user !== null && (bool) $user->actif
            && in_array($user->acces_groupe, ['lecture', 'complet'], true);
    }

    public static function administrer(?User $user): bool
    {
        return $user !== null && (bool) $user->actif && $user->acces_groupe === 'complet';
    }
}
