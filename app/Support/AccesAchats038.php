<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Droits des demandes d'achat. Demander : tout compte « demandeur » (coursier, responsable d'agence) et les membres directs de la
 * société hors simple lecteur. Tout voir : direction, comptable et accès groupe. Valider ou refuser : direction (et groupe complet).
 * Vérifier le justificatif d'achat : direction et comptable. Régler le seuil automatique et les demandeurs : direction.
 * Un demandeur ne voit que ses propres demandes.
 */
final class AccesAchats038
{
    private const ROLES_DEMANDEURS = ['direction', 'comptable', 'recouvrement', 'commercial', 'stock', 'juridique', 'intervenant'];

    public static function demandeurLimite(?User $user): bool
    {
        if ($user === null || ! (bool) $user->actif || $user->acces_groupe !== 'aucun') {
            return false;
        }
        $societe = self::societe($user);
        if ($societe === null) {
            return false;
        }
        return DB::table('demandeurs_achat_038')->where('user_id', $user->id)->where('societe_id', $societe)->where('actif', 1)->exists();
    }

    public static function demander(?User $user): bool
    {
        return self::demandeurLimite($user) || self::roleDirect($user, self::ROLES_DEMANDEURS);
    }

    public static function voirTout(?User $user): bool
    {
        if ($user === null || ! (bool) $user->actif) {
            return false;
        }

        return in_array($user->acces_groupe, ['lecture', 'complet'], true) || self::roleDirect($user, ['direction', 'comptable']);
    }

    public static function voir(?User $user): bool
    {
        return self::demander($user) || self::voirTout($user);
    }

    public static function valider(?User $user): bool
    {
        return $user !== null && (bool) $user->actif && ($user->acces_groupe === 'complet' || self::roleDirect($user, ['direction']));
    }

    public static function verifier(?User $user): bool
    {
        return $user !== null && (bool) $user->actif && ($user->acces_groupe === 'complet' || self::roleDirect($user, ['direction', 'comptable']));
    }

    public static function gerer(?User $user): bool
    {
        return self::valider($user);
    }

    /** @param list<string> $roles */
    private static function roleDirect(?User $user, array $roles): bool
    {
        if ($user === null || ! (bool) $user->actif || $user->acces_groupe !== 'aucun') {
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
