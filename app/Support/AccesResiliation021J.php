<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccesResiliation021J
{
    public static function voir(User $user): bool
    {
        return AccesStock021I::voir($user) || self::role($user, ['juridique']);
    }

    public static function demander(User $user): bool
    {
        if (!$user->actif || $user->acces_groupe === 'lecture') { return false; }
        if ($user->acces_groupe === 'complet') { return true; }
        return self::role($user, ['direction', 'commercial']);
    }

    public static function valider(User $user): bool
    {
        if (!$user->actif || $user->acces_groupe === 'lecture') { return false; }
        if ($user->acces_groupe === 'complet') { return true; }
        return self::role($user, ['direction']);
    }

    public static function restituer(User $user): bool
    {
        return AccesStock021I::ecrire($user);
    }

    private static function role(User $user, array $roles): bool
    {
        return DB::table('user_societes')->where('societe_id', SocieteActive::id($user))
            ->where('user_id', $user->id)->whereIn('role', $roles)->exists();
    }
}
