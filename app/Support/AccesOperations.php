<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccesOperations
{
    public static function voir(User $user): bool
    {
        $societe = SocieteActive::id($user);
        if (in_array($user->acces_groupe, ['lecture', 'complet'], true)) {
            return true;
        }
        return DB::table('user_societes')->where('societe_id', $societe)
            ->where('user_id', $user->id)->exists();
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
        // V2 ne comporte pas de rôle « technicien » : direction et stock au pilote.
        return DB::table('user_societes')->where('societe_id', $societe)
            ->where('user_id', $user->id)->whereIn('role', ['direction', 'stock', 'intervenant'])->exists();
    }
}
