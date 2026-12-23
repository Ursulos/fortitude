<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\AccesAchats038;
use App\Support\CatalogueAchats038;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Réglages des achats d'une société : seuil d'approbation automatique (0 = désactivé) et durée de validité d'une autorisation. */
final class ParametresAchats038
{
    /** @return array{seuil_approbation_auto: string, validite_jours: int} */
    public function lire(int $societe): array
    {
        $l = DB::table('parametres_achats_038')->where('societe_id', $societe)->first();

        return ['seuil_approbation_auto' => $l === null ? '0.00' : (string) $l->seuil_approbation_auto, 'validite_jours' => $l === null ? CatalogueAchats038::VALIDITE_DEFAUT_JOURS : (int) $l->validite_jours];
    }

    public function enregistrer(User $acteur, mixed $seuil, mixed $validiteJours): void
    {
        abort_unless(AccesAchats038::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $seuil = str_replace([' ', ','], ['', '.'], trim((string) $seuil));
        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $seuil) || (float) $seuil > CatalogueAchats038::MONTANT_MAX) {
            throw ValidationException::withMessages(['seuil_approbation_auto' => 'Seuil : un montant en MGA (0 pour désactiver l’approbation automatique).']);
        }
        $validite = trim((string) $validiteJours);
        if (! preg_match('/^\d{1,2}$/', $validite) || (int) $validite < 1 || (int) $validite > 60) {
            throw ValidationException::withMessages(['validite_jours' => 'Durée de validité : de 1 à 60 jours.']);
        }
        DB::transaction(function () use ($acteur, $societe, $seuil, $validite): void {
            $avant = $this->lire($societe);
            $existait = DB::table('parametres_achats_038')->where('societe_id', $societe)->exists();
            $apres = ['seuil_approbation_auto' => number_format((float) $seuil, 2, '.', ''), 'validite_jours' => (int) $validite];
            DB::table('parametres_achats_038')->updateOrInsert(['societe_id' => $societe], $apres + ['updated_by' => $acteur->id, 'updated_at' => now()]);
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'parametres_achats_038', 'row_id' => $societe, 'action' => $existait ? 'update' : 'create',
                'avant' => json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
        });
    }
}
