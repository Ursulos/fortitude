<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\AccesMandats024;
use App\Support\CatalogueServices024;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Mandats de service entre sociétés. Les accès dérivés sont des lignes user_societes portant mandat_id,
 * recalculées EN ENTIER par synchroniser() : un seul algorithme, donc aucun état intermédiaire incohérent.
 * Règles : P → C pour le service S donne à chaque collaborateur de P (société d'appartenance = P) le même rôle
 * dans C, pour les rôles du service qu'il détient DIRECTEMENT dans P. Aucune propagation en chaîne.
 */
final class MandatsService024
{
    private const MANDATS = 'mandats_service_024';

    public static function installe(): bool
    {
        $attributs = request()->attributes;
        if ($attributs->has('m24.installe')) {
            return (bool) $attributs->get('m24.installe');
        }
        $ok = Schema::hasTable(self::MANDATS)
            && Schema::hasColumn('user_societes', 'mandat_id')
            && Schema::hasColumn('users', 'societe_appartenance_id');
        $attributs->set('m24.installe', $ok);
        return $ok;
    }

    public function creer(User $acteur, int $prestataire, int $cliente, string $service): int
    {
        abort_unless(AccesMandats024::administrer($acteur), 403);
        abort_unless(self::installe(), 503, 'Migration 024 non appliquée.');
        if ($prestataire === $cliente) {
            throw ValidationException::withMessages(['societe_cliente_id' => 'La société prestataire et la cliente doivent être différentes.']);
        }
        if (! array_key_exists($service, CatalogueServices024::SERVICES)) {
            throw ValidationException::withMessages(['service' => 'Service inconnu.']);
        }
        return DB::transaction(function () use ($acteur, $prestataire, $cliente, $service): int {
            $actives = DB::table('societes')->whereIn('id', [$prestataire, $cliente])
                ->where('actif', 1)->lockForUpdate()->pluck('id')->all();
            if (count($actives) !== 2) {
                throw ValidationException::withMessages(['societe_prestataire_id' => 'Les deux sociétés doivent exister et être actives.']);
            }
            $existant = DB::table(self::MANDATS)->where('societe_prestataire_id', $prestataire)
                ->where('societe_cliente_id', $cliente)->where('service', $service)->lockForUpdate()->first();
            if ($existant !== null && (bool) $existant->actif) {
                throw ValidationException::withMessages(['service' => 'Ce mandat est déjà actif.']);
            }
            if ($existant !== null) {
                $id = (int) $existant->id;
                DB::table(self::MANDATS)->where('id', $id)->update([
                    'actif' => 1, 'revoque_par' => null, 'revoque_le' => null,
                    'motif_revocation' => null, 'updated_at' => now(),
                ]);
                $action = 'update';
            } else {
                $id = (int) DB::table(self::MANDATS)->insertGetId([
                    'societe_prestataire_id' => $prestataire, 'societe_cliente_id' => $cliente,
                    'service' => $service, 'actif' => 1, 'created_by' => $acteur->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $action = 'create';
            }
            $apres = ['prestataire' => $prestataire, 'cliente' => $cliente, 'service' => $service, 'actif' => 1];
            foreach ([$prestataire, $cliente] as $societe) {
                $this->auditer($acteur->id, $societe, self::MANDATS, $id, $action,
                    $action === 'update' ? ['actif' => 0] : null, $apres);
            }
            $this->synchroniser($acteur);
            return $id;
        });
    }

    public function revoquer(User $acteur, int $id, string $motif): void
    {
        abort_unless(AccesMandats024::administrer($acteur), 403);
        abort_unless(self::installe(), 503, 'Migration 024 non appliquée.');
        $motif = trim($motif);
        if (mb_strlen($motif) < 5) {
            throw ValidationException::withMessages(['motif' => 'Motif de révocation obligatoire (5 caractères minimum).']);
        }
        DB::transaction(function () use ($acteur, $id, $motif): void {
            $mandat = DB::table(self::MANDATS)->where('id', $id)->lockForUpdate()->first();
            abort_if($mandat === null || ! (bool) $mandat->actif, 404);
            DB::table(self::MANDATS)->where('id', $id)->update([
                'actif' => 0, 'revoque_par' => $acteur->id, 'revoque_le' => now(),
                'motif_revocation' => mb_substr($motif, 0, 200), 'updated_at' => now(),
            ]);
            foreach ([(int) $mandat->societe_prestataire_id, (int) $mandat->societe_cliente_id] as $societe) {
                $this->auditer($acteur->id, $societe, self::MANDATS, $id, 'update',
                    ['actif' => 1], ['actif' => 0, 'motif' => mb_substr($motif, 0, 200)]);
            }
            $this->synchroniser($acteur);
        });
    }

    public function definirAppartenance(User $acteur, int $userId, ?int $societeId): void
    {
        abort_unless(AccesMandats024::administrer($acteur), 403);
        abort_unless(self::installe(), 503, 'Migration 024 non appliquée.');
        DB::transaction(function () use ($acteur, $userId, $societeId): void {
            $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            if ($user === null || ! (bool) $user->actif) {
                throw ValidationException::withMessages(['utilisateur' => 'Utilisateur introuvable ou inactif.']);
            }
            if ($societeId !== null && ! DB::table('societes')->where('id', $societeId)->where('actif', 1)->exists()) {
                throw ValidationException::withMessages(['societe_id' => 'Société introuvable ou inactive.']);
            }
            $avant = $user->societe_appartenance_id === null ? null : (int) $user->societe_appartenance_id;
            if ($avant === $societeId) {
                return;
            }
            DB::table('users')->where('id', $userId)->update(['societe_appartenance_id' => $societeId]);
            foreach (array_unique(array_filter([$avant, $societeId], static fn ($v) => $v !== null)) as $societe) {
                $this->auditer($acteur->id, (int) $societe, 'users', $userId, 'update',
                    ['societe_appartenance_id' => $avant], ['societe_appartenance_id' => $societeId]);
            }
            $this->synchroniser($acteur);
        });
    }

    /** Recalcule tous les accès dérivés. Idempotent. @return array{ajoutes:int, retires:int} */
    public function synchroniser(?User $acteur = null): array
    {
        if (! self::installe()) {
            return ['ajoutes' => 0, 'retires' => 0];
        }
        return DB::transaction(function () use ($acteur): array {
            [$desire, $courant] = $this->calculer(true);
            $diff = $this->diff($desire, $courant);
            $acteurId = $acteur?->id;
            foreach ($diff['a_retirer'] as $l) {
                DB::table('user_societes')->where('user_id', $l['user_id'])->where('societe_id', $l['societe_id'])
                    ->where('role', $l['role'])->where('mandat_id', $l['mandat_id'])->delete();
                $this->auditer($acteurId, $l['societe_id'], 'user_societes', $l['user_id'], 'delete',
                    $this->detail($l), null);
            }
            foreach ($diff['a_ajouter'] as $l) {
                DB::table('user_societes')->insertOrIgnore([
                    'user_id' => $l['user_id'], 'societe_id' => $l['societe_id'],
                    'role' => $l['role'], 'mandat_id' => $l['mandat_id'],
                ]);
                $this->auditer($acteurId, $l['societe_id'], 'user_societes', $l['user_id'], 'create',
                    null, $this->detail($l));
            }
            return ['ajoutes' => count($diff['a_ajouter']), 'retires' => count($diff['a_retirer'])];
        });
    }

    /** Nombre d'écarts entre les accès dérivés attendus et ceux en base (0 = synchronisé). */
    public function ecarts(): int
    {
        if (! self::installe()) {
            return 0;
        }
        [$desire, $courant] = $this->calculer(false);
        $diff = $this->diff($desire, $courant);
        return count($diff['a_retirer']) + count($diff['a_ajouter']);
    }

    public function liste(): array
    {
        return DB::table(self::MANDATS.' as m')
            ->join('societes as p', 'p.id', '=', 'm.societe_prestataire_id')
            ->join('societes as c', 'c.id', '=', 'm.societe_cliente_id')
            ->orderByDesc('m.actif')->orderByDesc('m.id')
            ->selectRaw('m.id, m.service, m.actif, m.motif_revocation, p.nom AS prestataire, c.nom AS cliente, '
                .'(SELECT COUNT(*) FROM user_societes us WHERE us.mandat_id = m.id) AS acces')
            ->get()->all();
    }

    public function derives(): array
    {
        return DB::table('user_societes as us')
            ->join('users as u', 'u.id', '=', 'us.user_id')
            ->join(self::MANDATS.' as m', 'm.id', '=', 'us.mandat_id')
            ->join('societes as p', 'p.id', '=', 'm.societe_prestataire_id')
            ->join('societes as c', 'c.id', '=', 'us.societe_id')
            ->orderBy('c.nom')->orderBy('u.nom')->orderBy('us.role')->limit(500)
            ->get(['u.nom as utilisateur', 'us.role', 'm.service', 'p.nom as prestataire', 'c.nom as cliente'])->all();
    }

    public function collaborateurs(): array
    {
        return DB::table('users as u')->leftJoin('societes as s', 's.id', '=', 'u.societe_appartenance_id')
            ->where('u.actif', 1)->orderBy('u.nom')->limit(300)
            ->get(['u.id', 'u.nom', 'u.email', 'u.societe_appartenance_id', 's.nom as societe'])->all();
    }

    /** @return array{0: array<string, array>, 1: array<string, int>} */
    private function calculer(bool $verrou): array
    {
        $mandats = DB::table(self::MANDATS.' as m')
            ->join('societes as p', 'p.id', '=', 'm.societe_prestataire_id')
            ->join('societes as c', 'c.id', '=', 'm.societe_cliente_id')
            ->where('m.actif', 1)->where('p.actif', 1)->where('c.actif', 1)->orderBy('m.id')
            ->get(['m.id', 'm.societe_prestataire_id as p', 'm.societe_cliente_id as c', 'm.service']);
        $desire = [];
        foreach ($mandats as $m) {
            $roles = CatalogueServices024::rolesDeService((string) $m->service);
            if ($roles === []) {
                continue;
            }
            $lignes = DB::table('user_societes as us')->join('users as u', 'u.id', '=', 'us.user_id')
                ->where('us.societe_id', $m->p)->whereNull('us.mandat_id')->whereIn('us.role', $roles)
                ->where('u.actif', 1)->where('u.societe_appartenance_id', $m->p)
                ->get(['us.user_id', 'us.role']);
            foreach ($lignes as $l) {
                $cle = $l->user_id.'|'.$m->c.'|'.$l->role;
                $desire[$cle] ??= ['user_id' => (int) $l->user_id, 'societe_id' => (int) $m->c,
                    'role' => (string) $l->role, 'mandat_id' => (int) $m->id];
            }
        }
        $requete = DB::table('user_societes')->whereNotNull('mandat_id');
        if ($verrou) {
            $requete->lockForUpdate();
        }
        $courant = [];
        foreach ($requete->get() as $l) {
            $courant[$l->user_id.'|'.$l->societe_id.'|'.$l->role] = (int) $l->mandat_id;
        }
        return [$desire, $courant];
    }

    private function diff(array $desire, array $courant): array
    {
        $retirer = [];
        foreach ($courant as $cle => $mandatId) {
            if (! isset($desire[$cle]) || $desire[$cle]['mandat_id'] !== $mandatId) {
                [$u, $s, $r] = explode('|', (string) $cle, 3);
                $retirer[] = ['user_id' => (int) $u, 'societe_id' => (int) $s, 'role' => $r, 'mandat_id' => $mandatId];
            }
        }
        $ajouter = [];
        foreach ($desire as $cle => $l) {
            if (isset($courant[$cle]) && $courant[$cle] === $l['mandat_id']) {
                continue;
            }
            // Un rôle local direct identique prime : on ne crée pas de doublon dérivé.
            $direct = DB::table('user_societes')->where('user_id', $l['user_id'])->where('societe_id', $l['societe_id'])
                ->where('role', $l['role'])->whereNull('mandat_id')->exists();
            if (! $direct) {
                $ajouter[] = $l;
            }
        }
        return ['a_retirer' => $retirer, 'a_ajouter' => $ajouter];
    }

    private function detail(array $l): array
    {
        return ['user_id' => $l['user_id'], 'societe_id' => $l['societe_id'], 'role' => $l['role'],
            'origine' => 'mandat', 'mandat_id' => $l['mandat_id']];
    }

    private function auditer(?int $acteurId, int $societe, string $table, int $id, string $action, ?array $avant, ?array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe, 'user_id' => $acteurId, 'table_name' => $table,
            'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => $apres === null ? null : json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
