<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccesTresorerie
{
    public static function voir(User $user): bool
    {
        if (! $user->actif) {
            return false;
        }
        if (in_array($user->acces_groupe, ['lecture', 'complet'], true)) {
            return true;
        }
        return self::roleFinance($user);
    }

    public static function ecrire(User $user): bool
    {
        if (! $user->actif || $user->acces_groupe === 'lecture') {
            return false;
        }
        return $user->acces_groupe === 'complet' || self::roleFinance($user);
    }

    private static function roleFinance(User $user): bool
    {
        return DB::table('user_societes')
            ->where('societe_id', SocieteActive::id($user))
            ->where('user_id', $user->id)
            ->whereIn('role', ['direction', 'comptable'])
            ->exists();
    }
}
