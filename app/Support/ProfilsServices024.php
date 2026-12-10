<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use App\Services\MandatsService024;
use Illuminate\Support\Facades\DB;

/**
 * Profil d'accès « service » appliqué au commutateur de modules (022), point de contrôle unique des routes métier.
 * Un accès issu d'un mandat (ou un rôle de service seul) n'ouvre QUE les modules du catalogue, en lecture ou écriture.
 * Retourne null quand l'utilisateur a un rôle local classique : la logique historique s'applique alors telle quelle.
 */
final class ProfilsServices024
{
    public static function decision(User $user, int $societe, string $module, bool $ecriture): ?bool
    {
        if (! MandatsService024::installe()) {
            return null;
        }
        $lignes = DB::table('user_societes as us')
            ->leftJoin('mandats_service_024 as m', 'm.id', '=', 'us.mandat_id')
            ->where('us.user_id', $user->id)->where('us.societe_id', $societe)
            ->get(['us.role', 'us.mandat_id', 'm.actif as mandat_actif', 'm.service as mandat_service']);
        if ($lignes->isEmpty()) {
            return null;
        }
        $profils = [];
        foreach ($lignes as $ligne) {
            if ($ligne->mandat_id === null) {
                $service = CatalogueServices024::ROLES_SERVICE_SEULS[$ligne->role] ?? null;
                if ($service === null) {
                    return null; // rôle local classique : comportement historique.
                }
                $profils[$service][] = (string) $ligne->role;
            } elseif ((bool) $ligne->mandat_actif) {
                $profils[(string) $ligne->mandat_service][] = (string) $ligne->role;
            }
        }
        if ($profils === []) {
            return false; // uniquement des accès de mandats révoqués.
        }
        $roles = [];
        foreach ($profils as $service => $rolesService) {
            $niveau = CatalogueServices024::modules((string) $service)[$module] ?? null;
            if ($niveau === null || ($niveau === CatalogueServices024::LECTURE && $ecriture)) {
                continue;
            }
            $roles = array_merge($roles, $rolesService);
        }
        if ($roles === []) {
            return false;
        }
        $roles = array_values(array_unique($roles));
        $restrictions = DB::table('restrictions_roles_modules_022')
            ->where('societe_id', $societe)->where('module', $module)
            ->whereIn('role', $roles)->pluck('restriction', 'role')->all();
        foreach ($roles as $role) {
            $restriction = $restrictions[$role] ?? 'heritage';
            if ($restriction === 'heritage' || ($restriction === 'lecture' && ! $ecriture)) {
                return true;
            }
        }
        return false;
    }
}
