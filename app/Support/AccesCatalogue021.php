<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Autorisations explicites ; une lecture Groupe n'accorde jamais l'écriture. */
final class AccesCatalogue021
{
    public static function voir(User $user): bool
    {
        $societe = SocieteActive::id($user);
        if (in_array($user->acces_groupe, ['lecture', 'complet'], true)) {
            return true;
        }
        return DB::table('user_societes')->where('user_id', $user->id)
            ->where('societe_id', $societe)->exists();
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
        return DB::table('user_societes')->where('user_id', $user->id)
            ->where('societe_id', $societe)
            ->whereIn('role', ['direction', 'commercial'])->exists();
    }
}
