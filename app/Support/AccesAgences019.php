<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Administration des agences : direction locale ou direction groupe uniquement. */
final class AccesAgences019
{
    public static function consulter(?User $user): bool
    {
        if ($user === null || ! $user->actif) {
            return false;
        }
        if (in_array($user->acces_groupe, ['lecture', 'complet'], true)) {
            return true;
        }
        return DB::table('user_societes')
            ->where('societe_id', SocieteActive::id($user))
            ->where('user_id', $user->id)->exists();
    }

    public static function administrer(?User $user): bool
    {
        if ($user === null || ! $user->actif || $user->acces_groupe === 'lecture') {
            return false;
        }
        if ($user->acces_groupe === 'complet') {
            return true;
        }
        return DB::table('user_societes')
            ->where('societe_id', SocieteActive::id($user))
            ->where('user_id', $user->id)
            ->where('role', 'direction')->exists();
    }
}
