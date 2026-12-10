<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\Request;

/** Restrictions complémentaires aux Policies existantes, jamais une attribution de droit. */
final class ModulesSocietes022
{
    public const ROLES = ['direction','comptable','recouvrement','commercial','stock','lecteur','juridique','intervenant'];

    public const MODULES = [
        'clients' => 'Clients et agences',
        'commercial' => 'Prospection et performance commerciale',
        'contrats' => 'Contrats et échéances',
        'catalogue' => 'Catalogue produits et services',
        'stock' => 'Stock et matériel clients',
        'resiliations' => 'Résiliations et restitutions',
        'facturation' => 'Factures, encaissements et avoirs',
        'fournisseurs' => 'Fournisseurs',
        'tresorerie' => 'Trésorerie et rapprochements bancaires',
        'resultats' => 'Résultat de gestion provisoire',
        'recouvrement' => 'Recouvrement et pilotage financier',
        'operations' => 'SAV et réclamations',
        'travail' => 'Tâches et notifications',
        'importations' => 'Centre d’importation et reprise de données',
    ];

    /** Les routes Holding, sécurité, tableau de bord, changement de société et administration sont hors commutateur. */
    public static function moduleRoute(?string $route): ?string
    {
        if ($route === null || in_array($route, ['resultats021h.groupe', 'direction021l.groupe'], true)) {
            return null;
        }
        $patterns = [
            'clients' => ['clients.', 'agences019.'],
            'commercial' => ['commercial.', 'performance021k.'],
            'contrats' => ['contrats.'],
            'catalogue' => ['catalogue021.'],
            'stock' => ['stock021i.'],
            'resiliations' => ['resiliations021j.'],
            'facturation' => ['factures.', 'encaissements.', 'avoirs.', 'statistiques.'],
            'fournisseurs' => ['fournisseurs.'],
            'tresorerie' => ['tresorerie.', 'tresorerie021f.', 'tresorerie021g.', 'rapprochement.'],
            'resultats' => ['resultats021h.'],
            'recouvrement' => ['recouvrement.', 'pilotage021c.'],
            'operations' => ['operations.', 'reclamations.'],
            'travail' => ['travail018.'],
            'importations' => ['imports020.', 'imports-financiers.'],
        ];
        foreach ($patterns as $module => $prefixes) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($route, $prefix)) {
                    return $module;
                }
            }
        }
        return null;
    }

    public static function installationDisponible(): bool
    {
        return Schema::hasTable('modules_societes_022') && Schema::hasTable('restrictions_roles_modules_022');
    }

    public static function autorise(User $user, string $module, bool $ecriture = false): bool
    {
        if (! (bool) $user->actif || ! array_key_exists($module, self::MODULES)) {
            return false;
        }
        // Cache strictement lié à la requête HTTP : pas de cache entre sociétés ou sessions.
        $attributs = request()->attributes;
        $societeCle = 'm22.societe.'.(int) $user->id;
        if (! $attributs->has($societeCle)) {
            $attributs->set($societeCle, SocieteActive::id($user));
        }
        $societe = (int) $attributs->get($societeCle);
        $cle = 'm22.acces.'.(int) $user->id.'.'.$societe.'.'.$module.'.'.(int) $ecriture;
        if ($attributs->has($cle)) {
            return (bool) $attributs->get($cle);
        }
        $autorise = self::autoriseDansSociete($user, $societe, $module, $ecriture);
        $attributs->set($cle, $autorise);
        return $autorise;
    }

    public static function autoriseDansSociete(User $user, int $societe, string $module, bool $ecriture = false): bool
    {
        if (! (bool) $user->actif || $societe < 1 || ! array_key_exists($module, self::MODULES)) {
            return false;
        }
        if (! self::installationDisponible()) {
            // Ne jamais autoriser tacitement une fonctionnalité protégée avec un schéma incomplet.
            return false;
        }
        $actif = DB::table('modules_societes_022')->where('societe_id', $societe)
            ->where('module', $module)->value('actif');
        if ($actif !== null && ! (bool) $actif) {
            return false;
        }
        if ($user->acces_groupe === 'lecture') {
            return ! $ecriture;
        }
        if ($user->acces_groupe === 'complet') {
            return true;
        }
        // 024 : accès issus d'un mandat ou rôle de service seul = profil limité aux modules du catalogue.
        $profil = ProfilsServices024::decision($user, $societe, $module, $ecriture);
        if ($profil !== null) {
            return $profil;
        }
        $roles = DB::table('user_societes')->where('user_id', $user->id)
            ->where('societe_id', $societe)->pluck('role')->all();
        if ($roles === []) {
            return false;
        }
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

    public static function accesRoute(Request $request): bool
    {
        $module = self::moduleRoute($request->route()?->getName());
        if ($module === null) {
            return true;
        }
        $user = $request->user();
        return $user instanceof User && self::autorise($user, $module,
            ! in_array($request->method(), ['GET', 'HEAD'], true));
    }
}
