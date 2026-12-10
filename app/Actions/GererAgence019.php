<?php
declare(strict_types=1);

namespace App\Actions;

use App\Models\User;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Pas de suppression physique : conservation de l'historique client et des pièces. */
final class GererAgence019
{
    /** @param array{code:string,nom:string,actif:bool|int|string} $donnees */
    public function creer(User $acteur, array $donnees): int
    {
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($acteur, $societe, $donnees): int {
            $valeurs = [
                'societe_id' => $societe, 'code' => $donnees['code'],
                'nom' => $donnees['nom'], 'actif' => (int) $donnees['actif'],
            ];
            $id = (int) DB::table('agences')->insertGetId($valeurs);
            $this->auditer($acteur, $societe, $id, 'create', null, $valeurs);
            return $id;
        });
    }

    /** @param array{code:string,nom:string,actif:bool|int|string} $donnees */
    public function modifier(User $acteur, int $id, array $donnees): void
    {
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($acteur, $societe, $id, $donnees): void {
            $avant = DB::table('agences')->where('societe_id', $societe)
                ->where('id', $id)->lockForUpdate()->first();
            abort_if($avant === null, 404);
            $valeurs = [
                'code' => $donnees['code'], 'nom' => $donnees['nom'],
                'actif' => (int) $donnees['actif'],
            ];
            if (! $valeurs['actif'] && (bool) $avant->actif
                && DB::table('clients')->where('societe_id', $societe)->where('agence_id', $id)->exists()) {
                throw ValidationException::withMessages([
                    'actif' => 'Agence utilisée par des clients : réaffectez-les avant la désactivation.',
                ]);
            }
            DB::table('agences')->where('societe_id', $societe)->where('id', $id)->update($valeurs);
            $this->auditer($acteur, $societe, $id, 'update', (array) $avant, $valeurs);
        });
    }

    private function auditer(User $acteur, int $societe, int $id, string $action,
        ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe, 'user_id' => $acteur->id,
            'table_name' => 'agences', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
