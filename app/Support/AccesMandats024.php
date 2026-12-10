<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/** Les mandats engagent deux sociétés : réservés à la direction groupe. */
final class AccesMandats024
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
