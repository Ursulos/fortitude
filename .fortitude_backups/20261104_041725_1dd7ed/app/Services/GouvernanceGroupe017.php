<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Actions atomiques : aucune modification aux tables financières, aucun accès groupe attribué. */
final class GouvernanceGroupe017
{
    public function creerSocieteInactive(User $acteur, array $donnees): int
    {
        return DB::transaction(function () use ($acteur, $donnees): int {
            $id = (int) DB::table('societes')->insertGetId([
                'code' => strtoupper(trim($donnees['code'])),
                'nom' => trim($donnees['nom']),
                'devise' => 'MGA',
                // Les paramètres légaux/fiscaux doivent être validés avant activation.
                'actif' => 0,
            ]);
            $this->auditer($acteur, $id, 'societes', $id, 'create', null, [
                'code' => strtoupper(trim($donnees['code'])),
                'nom' => trim($donnees['nom']),
                'actif' => 0,
            ]);
            return $id;
        });
    }

    public function attribuerRoleLocal(User $acteur, int $societe, int $userId, string $role): void
    {
        DB::transaction(function () use ($acteur, $societe, $userId, $role): void {
            $societeLigne = DB::table('societes')->where('id', $societe)->lockForUpdate()->first();
            if ($societeLigne === null) {
                abort(404);
            }
            $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            if ($user === null || ! $user->actif) {
                throw ValidationException::withMessages(['user_id' => 'Utilisateur introuvable ou inactif.']);
            }
            $existe = DB::table('user_societes')->where('societe_id', $societe)
                ->where('user_id', $userId)->where('role', $role)->exists();
            if ($existe) {
                throw ValidationException::withMessages(['role' => 'Ce rôle local est déjà attribué.']);
            }
            DB::table('user_societes')->insert([
                'societe_id' => $societe, 'user_id' => $userId, 'role' => $role,
            ]);
            $this->auditer($acteur, $societe, 'user_societes', $userId, 'create', null, [
                'user_id' => $userId, 'societe_id' => $societe, 'role' => $role,
            ]);
        });
    }

    public function retirerRoleLocal(User $acteur, int $societe, int $userId, string $role): void
    {
        DB::transaction(function () use ($acteur, $societe, $userId, $role): void {
            if (! DB::table('societes')->where('id', $societe)->lockForUpdate()->exists()) {
                abort(404);
            }
            $existe = DB::table('user_societes')->where('societe_id', $societe)
                ->where('user_id', $userId)->where('role', $role)->exists();
            if (! $existe) {
                abort(404);
            }
            // Une société active ne peut perdre son dernier directeur local actif.
            if ($role === 'direction') {
                $actif = DB::table('societes')->where('id', $societe)->value('actif');
                if ((bool) $actif) {
                    $nombre = DB::table('user_societes as a')
                        ->join('users as u', 'u.id', '=', 'a.user_id')
                        ->where('a.societe_id', $societe)->where('a.role', 'direction')
                        ->where('u.actif', 1)->count();
                    $cibleActive = DB::table('users')->where('id', $userId)->value('actif');
                    if ($cibleActive && $nombre <= 1) {
                        throw ValidationException::withMessages([
                            'role' => 'Dernière direction locale active : affectez un autre directeur avant la révocation.',
                        ]);
                    }
                }
            }
            DB::table('user_societes')->where('societe_id', $societe)
                ->where('user_id', $userId)->where('role', $role)->delete();
            $this->auditer($acteur, $societe, 'user_societes', $userId, 'delete', [
                'user_id' => $userId, 'societe_id' => $societe, 'role' => $role,
            ], null);
        });
    }

    private function auditer(User $acteur, int $societe, string $table, int $id,
        string $action, ?array $avant, ?array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe,
            'user_id' => $acteur->id,
            'table_name' => $table,
            'row_id' => $id,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => $apres === null ? null : json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
