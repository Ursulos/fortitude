<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Droits des ressources humaines. Les dossiers du personnel sont des données personnelles : seuls les membres DIRECTS de la
 * société (jamais un accès dérivé d'un mandat de service) et la direction groupe « complet » y accèdent ; un accès groupe
 * « lecture » n'y a pas accès. Voir et tenir les dossiers : direction et juridique (RH). Décider d'un congé : direction.
 */
final class AccesRh034
{
    public static function voir(?User $user): bool
    {
        return self::autorise($user, ['direction', 'juridique']);
    }

    public static function gerer(?User $user): bool
    {
        return self::autorise($user, ['direction', 'juridique']);
    }

    public static function decider(?User $user): bool
    {
        return self::autorise($user, ['direction']);
    }

    /** @param list<string> $roles */
    private static function autorise(?User $user, array $roles): bool
    {
        if ($user === null || ! (bool) $user->actif) {
            return false;
        }
        if ($user->acces_groupe === 'complet') {
            return true;
        }
        if ($user->acces_groupe === 'lecture') {
            return false;
        }
        try {
            $societe = SocieteActive::id($user);
        } catch (AuthorizationException) {
            return false; // société active non autorisée : aucun droit, sans exception (ex. affichage du menu)
        }

        return DB::table('user_societes')->where('user_id', $user->id)->where('societe_id', $societe)
            ->whereNull('mandat_id')->whereIn('role', $roles)->exists();
    }
}
