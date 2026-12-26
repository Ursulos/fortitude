<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use App\Services\CongesRh034;
use Illuminate\Support\Facades\DB;

final class FournisseurRh implements FournisseurNotifications039
{
    use Outils039;

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('conges_034', 'salaries_034')) {
            return [];
        }
        $els = [];
        if ($this->aRole($roles, ['direction'])) {
            foreach (DB::table('conges_034 as c')->join('salaries_034 as s', 's.id', '=', 'c.salarie_id')->where('c.societe_id', $societe)->where('c.statut', 'demande')->orderBy('c.debut')->limit(30)
                ->get(['c.id', 'c.type', 'c.debut', 'c.fin', 'c.jours', 'c.created_at', 's.nom', 's.prenom']) as $c) {
                $els[] = $this->element('conge-a-decider-'.$c->id, 2, 'Demande de congé à décider', $c->prenom.' '.$c->nom.' — '.(CongesRh034::TYPES[$c->type] ?? $c->type).' du '.$this->jma($c->debut).' au '.$this->jma($c->fin).' ('.rtrim(rtrim(number_format((float) $c->jours, 1, ',', ''), '0'), ',').' j)',
                    route('rh.conges', ['statut' => 'demande'], false), $c->created_at, true);
            }
        }
        if ($this->aRole($roles, ['direction', 'juridique'])) {
            $limite = now()->addDays(30)->toDateString();
            foreach (DB::table('salaries_034')->where('societe_id', $societe)->where('statut', '!=', 'sorti')->whereNotNull('date_fin_contrat')->where('date_fin_contrat', '<=', $limite)->orderBy('date_fin_contrat')->limit(30)
                ->get(['id', 'nom', 'prenom', 'type_contrat', 'date_fin_contrat']) as $s) {
                $jours = (int) now()->startOfDay()->diffInDays(\Illuminate\Support\Carbon::parse($s->date_fin_contrat)->startOfDay(), false);
                $els[] = $this->element('rh-contrat-'.$s->id.'-'.$s->date_fin_contrat, $jours <= 7 ? 3 : 2, $jours < 0 ? 'Contrat échu' : 'Contrat bientôt à échéance',
                    $s->prenom.' '.$s->nom.' — '.strtoupper((string) $s->type_contrat).' jusqu’au '.$this->jma($s->date_fin_contrat), route('rh.index', [], false), $s->date_fin_contrat, true);
            }
        }

        return $els;
    }
}
