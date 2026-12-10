<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;

final class AccesHolding
{
    public static function voir(?User $user): bool
    {
        return $user !== null
            && (bool) $user->actif
            && in_array($user->acces_groupe, ['complet', 'lecture'], true);
    }
}
