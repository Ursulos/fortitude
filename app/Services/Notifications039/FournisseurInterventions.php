<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use App\Support\CatalogueAlarmes035;
use Illuminate\Support\Facades\DB;

/** Demandes d'intervention entre sociétés : côté prestataire (à traiter) et côté demandeur (réponses). */
final class FournisseurInterventions implements FournisseurNotifications039
{
    use Outils039;

    private const LIBELLES = ['acceptee' => 'Intervention acceptée', 'sur_place' => 'Équipe sur place', 'terminee' => 'Mission terminée', 'refusee' => 'Intervention refusée'];

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('demandes_intervention_037')) {
            return [];
        }
        $els = [];
        if ($this->aRole($roles, ['stock', 'direction'])) {
            foreach (DB::table('demandes_intervention_037 as d')->join('alarmes_035 as al', 'al.id', '=', 'd.alarme_id')->join('abonnes_alarme_035 as ab', 'ab.id', '=', 'al.abonne_id')
                ->join('sites_clients as s', 's.id', '=', 'ab.site_client_id')->join('societes as so', 'so.id', '=', 'd.societe_id')
                ->join('mandats_service_024 as m', static function ($j): void {
                    $j->on('m.societe_cliente_id', '=', 'd.societe_id')->on('m.societe_prestataire_id', '=', 'd.societe_prestataire_id')->where('m.service', 'intervention')->where('m.actif', 1);
                })->where('d.societe_prestataire_id', $societe)->where('d.statut', 'demandee')->orderBy('al.priorite')->orderBy('d.demandee_le')->limit(30)
                ->get(['d.id', 'd.demandee_le', 'al.type', 'al.priorite', 's.nom as site', 's.adresse', 's.ville', 'so.nom as demandeur']) as $d) {
                $els[] = $this->element('interv-demande-'.$d->id, (int) $d->priorite <= 2 ? 3 : 2, 'Intervention demandée par '.$d->demandeur,
                    (CatalogueAlarmes035::TYPES[$d->type] ?? $d->type).' — '.$d->site.', '.trim($d->adresse.' '.$d->ville), route('operations.garde.interventions', [], false), $d->demandee_le, true);
            }
        }
        foreach (DB::table('demandes_intervention_037 as d')->join('societes as p', 'p.id', '=', 'd.societe_prestataire_id')->where('d.societe_id', $societe)->where('d.demandee_par', $userId)
            ->whereIn('d.statut', array_keys(self::LIBELLES))->where('d.updated_at', '>=', now()->subDays(2))->orderByDesc('d.updated_at')->limit(10)
            ->get(['d.id', 'd.alarme_id', 'd.statut', 'd.delai_estime_minutes', 'd.motif', 'd.updated_at', 'p.nom as prestataire']) as $d) {
            $detail = match ($d->statut) {
                'acceptee' => 'arrivée estimée dans '.$d->delai_estime_minutes.' min',
                'refusee' => (string) $d->motif,
                default => '',
            };
            $els[] = $this->element('interv-'.$d->id.'-'.$d->statut, $d->statut === 'refusee' ? 3 : 1, self::LIBELLES[$d->statut].' — alarme n° '.$d->alarme_id, $d->prestataire.($detail !== '' ? ' : '.$detail : ''),
                route('operations.alarmes.show', $d->alarme_id, false), $d->updated_at, false);
        }

        return $els;
    }
}
