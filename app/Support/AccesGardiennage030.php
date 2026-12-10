<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Droits du gardiennage. Les données des agents sont personnelles : seuls les membres DIRECTS de la société y accèdent
 * (jamais un accès dérivé d'un mandat de service). Gérer agents et postes : direction ; planifier et pointer : direction et stock.
 */
final class AccesGardiennage030
{
    public static function voir(?User $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (in_array($user->acces_groupe, ['lecture', 'complet'], true)) {
            return true;
        }
        return self::roleDirect($user, ['direction', 'stock', 'comptable', 'commercial', 'recouvrement', 'lecteur', 'juridique']);
    }

    public static function gerer(?User $user): bool
    {
        return $user !== null && ($user->acces_groupe === 'complet' || self::roleDirect($user, ['direction']));
    }

    public static function planifier(?User $user): bool
    {
        return $user !== null && ($user->acces_groupe === 'complet' || self::roleDirect($user, ['direction', 'stock']));
    }

    /** @param list<string> $roles */
    private static function roleDirect(User $user, array $roles): bool
    {
        try {
            $societe = SocieteActive::id($user);
        } catch (AuthorizationException) {
            return false; // société active non autorisée pour cet utilisateur : aucun droit, sans lever d'exception (ex. affichage du menu)
        }
        return DB::table('user_societes')->where('user_id', $user->id)->where('societe_id', $societe)
            ->whereNull('mandat_id')->whereIn('role', $roles)->exists();
    }
}
