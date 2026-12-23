<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\AccesAchats038;
use App\Support\SocieteActive;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Comptes « demandeurs » (coursiers, responsables d'agence) : accès limité aux demandes d'achat, rien d'autre. Un compte n'est
 * éligible que s'il est membre direct de la société avec le seul rôle « lecteur » : les comptes de gestion ne sont jamais confinés.
 */
final class DemandeursAchat038
{
    /** @return Collection<int, object> */
    public function liste(User $acteur): Collection
    {
        $societe = SocieteActive::id($acteur);

        return DB::table('demandeurs_achat_038 as d')->join('users as u', 'u.id', '=', 'd.user_id')->leftJoin('agences as a', 'a.id', '=', 'd.agence_id')
            ->where('d.societe_id', $societe)->orderByDesc('d.actif')->orderBy('u.nom')->get(['d.id', 'd.user_id', 'd.actif', 'u.nom', 'u.email', 'u.actif as compte_actif', 'a.nom as agence_nom', 'a.code as agence_code']);
    }

    /** @return Collection<int, object> comptes éligibles : membres directs avec le seul rôle lecteur, pas encore demandeurs */
    public function eligibles(User $acteur): Collection
    {
        $societe = SocieteActive::id($acteur);

        return DB::table('users as u')->join('user_societes as us', static function ($j) use ($societe): void {
            $j->on('us.user_id', '=', 'u.id')->where('us.societe_id', $societe)->whereNull('us.mandat_id');
        })->where('u.actif', 1)->where('u.acces_groupe', 'aucun')->groupBy('u.id', 'u.nom', 'u.email')
            ->havingRaw("SUM(us.role <> 'lecteur') = 0")->orderBy('u.nom')
            ->get(['u.id', 'u.nom', 'u.email'])->reject(fn ($u) => DB::table('demandeurs_achat_038')->where('societe_id', $societe)->where('user_id', $u->id)->exists())->values();
    }

    public function ajouter(User $acteur, int $userId, ?int $agenceId): int
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($acteur, $societe, $userId, $agenceId): int {
            $cible = DB::table('users')->where('id', $userId)->where('actif', 1)->first();
            $roles = DB::table('user_societes')->where('user_id', $userId)->where('societe_id', $societe)->whereNull('mandat_id')->pluck('role')->all();
            if ($cible === null || $roles === []) {
                throw ValidationException::withMessages(['user_id' => 'Compte actif introuvable dans cette société.']);
            }
            if ($cible->acces_groupe !== 'aucun' || array_diff($roles, ['lecteur']) !== []) {
                throw ValidationException::withMessages(['user_id' => 'Ce compte a un rôle de gestion : un demandeur doit avoir le seul rôle « lecteur » dans la société.']);
            }
            if (DB::table('demandeurs_achat_038')->where('societe_id', $societe)->where('user_id', $userId)->exists()) {
                throw ValidationException::withMessages(['user_id' => 'Ce compte est déjà demandeur.']);
            }
            $this->verifierAgence($agenceId, $societe);
            $id = (int) DB::table('demandeurs_achat_038')->insertGetId(['societe_id' => $societe, 'user_id' => $userId, 'agence_id' => $agenceId, 'actif' => 1, 'created_by' => $acteur->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'demandeurs_achat_038', 'row_id' => $id, 'action' => 'create', 'avant' => null,
                'apres' => json_encode(['user_id' => $userId, 'agence_id' => $agenceId], JSON_THROW_ON_ERROR)]);

            return $id;
        });
    }

    public function changer(User $acteur, int $id, bool $actif, ?int $agenceId): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($acteur, $societe, $id, $actif, $agenceId): void {
            $d = DB::table('demandeurs_achat_038')->where('id', $id)->where('societe_id', $societe)->lockForUpdate()->first();
            abort_if($d === null, 404);
            $this->verifierAgence($agenceId, $societe);
            DB::table('demandeurs_achat_038')->where('id', $id)->update(['actif' => $actif ? 1 : 0, 'agence_id' => $agenceId, 'updated_at' => now()]);
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'demandeurs_achat_038', 'row_id' => $id, 'action' => 'update',
                'avant' => json_encode(['actif' => (int) $d->actif, 'agence_id' => $d->agence_id], JSON_THROW_ON_ERROR), 'apres' => json_encode(['actif' => $actif ? 1 : 0, 'agence_id' => $agenceId], JSON_THROW_ON_ERROR)]);
        });
    }

    public function agenceDe(User $user): ?int
    {
        $v = DB::table('demandeurs_achat_038')->where('user_id', $user->id)->where('societe_id', SocieteActive::id($user))->where('actif', 1)->value('agence_id');

        return $v === null ? null : (int) $v;
    }

    private function verifierAgence(?int $agenceId, int $societe): void
    {
        if ($agenceId !== null && ! DB::table('agences')->where('id', $agenceId)->where('societe_id', $societe)->where('actif', 1)->exists()) {
            throw ValidationException::withMessages(['agence_id' => 'Agence introuvable dans cette société.']);
        }
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesAchats038::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }
}
