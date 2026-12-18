<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Alarme035;
use App\Support\CatalogueAlarmes035;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Tableau de bord de la télésurveillance : file en cours, délais de prise en charge, fausses alarmes (30 jours). Lecture seule. */
final class IndicateursAlarmes035
{
    /** @return array{ouvertes:int, nouvelles:int, hors_delai:int, aujourdhui:int, total_30j:int, fausses_30j:int, taux_fausses:?float, delai_moyen:?int, respect_delai:?float, sites_fausses: list<array{abonne_id:int, numero_abonne:string, site:string, client:string, n:int, a_traiter:bool}>} */
    public function lire(): array
    {
        $maintenant = CarbonImmutable::now();
        $debutJour = $maintenant->startOfDay()->format('Y-m-d H:i:s');
        $depuis = $maintenant->subDays(30)->format('Y-m-d H:i:s');
        $nouvelles = Alarme035::query()->where('statut', 'nouvelle');
        $horsDelai = (clone $nouvelles)->whereRaw('TIMESTAMPDIFF(SECOND, recu_le, ?) > delai_cible_secondes', [$maintenant->format('Y-m-d H:i:s')])->count();
        $periode = Alarme035::query()->where('recu_le', '>=', $depuis);
        $prises = (clone $periode)->whereNotNull('prise_en_charge_le');
        $delaiMoyen = (clone $prises)->selectRaw('AVG(TIMESTAMPDIFF(SECOND, recu_le, prise_en_charge_le)) AS d')->value('d');
        $nbPrises = (clone $prises)->count();
        $dansLesDelais = (clone $prises)->whereRaw('TIMESTAMPDIFF(SECOND, recu_le, prise_en_charge_le) <= delai_cible_secondes')->count();
        $fausses = (clone $periode)->where('resultat', 'fausse_alarme')->count();
        $clotureesHorsTest = (clone $periode)->where('statut', 'cloturee')->where('resultat', '!=', 'test')->count();
        $sites = Alarme035::query()->join('abonnes_alarme_035 as a', 'a.id', '=', 'alarmes_035.abonne_id')->join('sites_clients as s', 's.id', '=', 'a.site_client_id')->join('clients as c', 'c.id', '=', 's.client_id')
            ->where('alarmes_035.recu_le', '>=', $depuis)->where('alarmes_035.resultat', 'fausse_alarme')
            ->groupBy('a.id', 'a.numero_abonne', 's.nom', 'c.nom')->orderByRaw('COUNT(*) DESC')->orderBy('a.numero_abonne')->limit(5)
            ->get(['a.id as abonne_id', 'a.numero_abonne', 's.nom as site', 'c.nom as client', DB::raw('COUNT(*) as n')]);

        return [
            'ouvertes' => Alarme035::query()->where('statut', '!=', 'cloturee')->count(),
            'nouvelles' => (clone $nouvelles)->count(),
            'hors_delai' => $horsDelai,
            'aujourdhui' => Alarme035::query()->where('recu_le', '>=', $debutJour)->count(),
            'total_30j' => (clone $periode)->count(),
            'fausses_30j' => $fausses,
            'taux_fausses' => $clotureesHorsTest > 0 ? round($fausses * 100 / $clotureesHorsTest, 1) : null,
            'delai_moyen' => $delaiMoyen === null ? null : (int) round((float) $delaiMoyen),
            'respect_delai' => $nbPrises > 0 ? round($dansLesDelais * 100 / $nbPrises, 1) : null,
            'sites_fausses' => $sites->map(static fn ($r): array => ['abonne_id' => (int) $r->abonne_id, 'numero_abonne' => (string) $r->numero_abonne, 'site' => (string) $r->site,
                'client' => (string) $r->client, 'n' => (int) $r->n, 'a_traiter' => (int) $r->n >= CatalogueAlarmes035::FAUSSES_ALARMES_SEUIL])->all(),
        ];
    }
}
