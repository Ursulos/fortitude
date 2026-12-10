<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccesRecouvrement
{
    public static function voir(User $user): bool
    {
        $societe = SocieteActive::id($user);
        if (in_array($user->acces_groupe, ['complet', 'lecture'], true)) {
            return true;
        }

        return DB::table('user_societes')
            ->where('user_id', $user->id)
            ->where('societe_id', $societe)
            ->whereIn('role', ['direction', 'recouvrement', 'comptable', 'lecteur'])
            ->exists();
    }

    public static function ecrire(User $user): bool
    {
        $societe = SocieteActive::id($user);
        if ($user->acces_groupe === 'lecture') {
            return false;
        }
        if ($user->acces_groupe === 'complet') {
            return true;
        }

        return DB::table('user_societes')
            ->where('user_id', $user->id)
            ->where('societe_id', $societe)
            ->whereIn('role', ['direction', 'recouvrement'])
            ->exists();
    }
}
