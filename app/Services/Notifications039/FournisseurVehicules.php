<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use Illuminate\Support\Facades\DB;

final class FournisseurVehicules implements FournisseurNotifications039
{
    use Outils039;

    private const ECHEANCES = ['assurance_jusqu_au' => 'Assurance', 'visite_technique_jusqu_au' => 'Visite technique', 'entretien_prevu_le' => 'Entretien'];

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('vehicules_033') || ! $this->aRole($roles, ['direction', 'stock'])) {
            return [];
        }
        $els = [];
        $aujourdhui = now()->startOfDay();
        $limite = now()->addDays(30)->toDateString();
        foreach (DB::table('vehicules_033')->where('societe_id', $societe)->where('statut', '!=', 'retire')->orderBy('libelle')->get(['id', 'immatriculation', 'libelle', 'assurance_jusqu_au', 'visite_technique_jusqu_au', 'entretien_prevu_le']) as $v) {
            foreach (self::ECHEANCES as $champ => $libelle) {
                if ($v->{$champ} === null || (string) $v->{$champ} > $limite) {
                    continue;
                }
                $jours = (int) $aujourdhui->diffInDays(\Illuminate\Support\Carbon::parse((string) $v->{$champ})->startOfDay(), false);
                $els[] = $this->element('veh-'.$v->id.'-'.$champ.'-'.$v->{$champ}, $jours < 0 ? 3 : ($jours <= 7 ? 2 : 1), $libelle.($jours < 0 ? ' échue' : ' à renouveler'),
                    $v->immatriculation.' — '.$v->libelle.' : '.($jours < 0 ? 'échue depuis le ' : 'échéance le ').$this->jma($v->{$champ}), route('operations.garde.vehicules', [], false), $v->{$champ}, true);
            }
        }

        return array_slice($els, 0, 40);
    }
}
