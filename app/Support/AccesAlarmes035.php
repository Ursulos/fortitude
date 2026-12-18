<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Droits de la télésurveillance. Consulter : direction, intervenant et lecteur (rôles locaux ou issus d'un mandat, par exemple
 * l'équipe d'intervention d'une autre société du groupe), accès groupe lecture ou complet. Traiter une alarme : direction et
 * intervenant. Tenir les abonnés et leurs contacts : direction. Le mot de passe verbal ne se définit et ne s'affiche que
 * pour les membres DIRECTS de la société (direction, et intervenant pour l'affichage) : jamais par mandat ni par accès groupe.
 */
final class AccesAlarmes035
{
    public static function voir(?User $user): bool
    {
        return self::autorise($user, ['direction', 'intervenant', 'lecteur'], true, true);
    }

    public static function traiter(?User $user): bool
    {
        return self::autorise($user, ['direction', 'intervenant'], false, true);
    }

    public static function gerer(?User $user): bool
    {
        return self::autorise($user, ['direction'], false, false);
    }

    public static function definirMotDePasse(?User $user): bool
    {
        return self::roleDirect($user, ['direction']);
    }

    public static function afficherMotDePasse(?User $user): bool
    {
        return self::roleDirect($user, ['direction', 'intervenant']);
    }

    /** @param list<string> $roles */
    private static function autorise(?User $user, array $roles, bool $groupeLecture, bool $mandats): bool
    {
        if ($user === null || ! (bool) $user->actif) {
            return false;
        }
        if ($user->acces_groupe === 'complet') {
            return true;
        }
        if ($user->acces_groupe === 'lecture') {
            return $groupeLecture;
        }
        $societe = self::societe($user);
        if ($societe === null) {
            return false;
        }
        $q = DB::table('user_societes')->where('user_id', $user->id)->where('societe_id', $societe)->whereIn('role', $roles);
        if (! $mandats) {
            $q->whereNull('mandat_id');
        }

        return $q->exists();
    }

    /** @param list<string> $roles */
    private static function roleDirect(?User $user, array $roles): bool
    {
        if ($user === null || ! (bool) $user->actif || in_array($user->acces_groupe, ['lecture', 'complet'], true)) {
            return false;
        }
        $societe = self::societe($user);

        return $societe !== null && DB::table('user_societes')->where('user_id', $user->id)->where('societe_id', $societe)->whereNull('mandat_id')->whereIn('role', $roles)->exists();
    }

    private static function societe(User $user): ?int
    {
        try {
            return SocieteActive::id($user);
        } catch (AuthorizationException) {
            return null; // société active non autorisée : aucun droit, sans exception (ex. affichage du menu)
        }
    }
}
