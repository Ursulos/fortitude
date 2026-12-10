<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\AccesHolding;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Consolidation strictement réservée aux accès groupe ; les tables sont interrogées
 * avec societe_id et agrégées sans modifier la société active en session.
 * Montants uniquement DECIMAL MySQL et BigDecimal côté PHP (jamais de float).
 */
final class ConsolidationHolding
{
    /** @var list<string> */
    private const MONTANTS_ANNUELS = [
        'facture_ttc', 'avoirs_imputes', 'facture_net', 'encaisse',
        'encaisse_sur_factures', 'ca_signe_ht',
    ];

    /** @var list<string> */
    private const MONTANTS_SITUATION = [
        'impaye_echu', 'non_echu', 'total_du', 'credit',
        'tranche_0_30', 'tranche_31_60', 'tranche_plus_60',
        'fournisseurs_restant', 'fournisseurs_retard', 'fournisseurs_proche',
        'non_depose', 'stock_valeur', 'encaisse_semaine',
        'encaisse_semaine_precedente', 'encaisse_30_jours',
    ];

    /** @return array<string, mixed> */
    public function calculer(User $user, int $annee): array
    {
        if (! AccesHolding::voir($user)) {
            throw new AuthorizationException('Accès Holding réservé à la direction ou lecture groupe.');
        }
        if ($annee < 2001 || $annee > 2100) {
            throw new InvalidArgumentException('Année hors limites.');
        }

        $societes = DB::table('societes')->orderBy('nom')->get(['id', 'code', 'nom', 'actif']);
        $lignes = [];
        foreach ($societes as $societe) {
            $id = (int) $societe->id;
            $lignes[$id] = [
                'id' => $id,
                'code' => (string) $societe->code,
                'nom' => (string) $societe->nom,
                'actif' => (bool) $societe->actif,
                'annuel' => [$annee - 1 => $this->annuelVide(), $annee => $this->annuelVide()],
                'situation' => $this->situationVide(),
                'compteurs' => [
                    'clients' => 0, 'reclamations_ouvertes' => 0,
                    'relances_a_faire' => 0, 'promesses_depassees' => 0,
                    'resiliations' => 0, 'articles_sous_seuil' => 0,
                    'articles_rupture' => 0, 'articles_non_valorises' => 0,
                ],
                'resiliations_trimestres' => [1 => 0, 2 => 0, 3 => 0, 4 => 0],
            ];
        }

        $premier = sprintf('%04d-01-01', $annee - 1);
        $dernier = sprintf('%04d-12-31', $annee);
        $debutN = sprintf('%04d-01-01', $annee);
        $finN = sprintf('%04d-12-31', $annee);
        $aujourdhui = now()->toDateString();
        $lundi = now()->startOfWeek()->toDateString();
        $lundiPrecedent = now()->startOfWeek()->subWeek()->toDateString();
        $dimanchePrecedent = now()->startOfWeek()->subDay()->toDateString();
        $debut30 = now()->subDays(29)->toDateString();

        // Factures émises ; reprises Sage strictement exclues du facturé N et N-1.
        foreach (DB::table('factures')->where('origine', 'facture')
            ->whereBetween('date_facture', [$premier, $dernier])
            ->select('societe_id')->selectRaw('YEAR(date_facture) AS annee')
            ->selectRaw('COUNT(*) AS nombre')
            ->selectRaw('COALESCE(SUM(montant_ht + tva),0) AS facture_ttc')
            ->groupBy('societe_id')->groupByRaw('YEAR(date_facture)')->get() as $r) {
            $id = (int) $r->societe_id;
            $y = (int) $r->annee;
            if (isset($lignes[$id]['annuel'][$y])) {
                $lignes[$id]['annuel'][$y]['nombre_factures'] = (int) $r->nombre;
                $lignes[$id]['annuel'][$y]['facture_ttc'] = $this->decimal($r->facture_ttc);
            }
        }

        // Avoirs effectivement imputés aux factures de l'année, même si l'avoir est postérieur.
        foreach (DB::table('v_factures_calc')->where('origine', 'facture')
            ->whereBetween('date_facture', [$premier, $dernier])
            ->select('societe_id')->selectRaw('YEAR(date_facture) AS annee')
            ->selectRaw('COALESCE(SUM(avoirs_facture + credit_global_impute),0) AS montant')
            ->groupBy('societe_id')->groupByRaw('YEAR(date_facture)')->get() as $r) {
            $id = (int) $r->societe_id;
            $y = (int) $r->annee;
            if (isset($lignes[$id]['annuel'][$y])) {
                $lignes[$id]['annuel'][$y]['avoirs_imputes'] = $this->decimal($r->montant);
            }
        }

        // Encaissements datés de N/N-1, tous statuts sauf rejeté.
        foreach (DB::table('encaissements')->where('statut', '<>', 'rejete')
            ->whereBetween('date_encaissement', [$premier, $dernier])
            ->select('societe_id')->selectRaw('YEAR(date_encaissement) AS annee')
            ->selectRaw('COALESCE(SUM(montant),0) AS encaisse')
            ->groupBy('societe_id')->groupByRaw('YEAR(date_encaissement)')->get() as $r) {
            $id = (int) $r->societe_id;
            $y = (int) $r->annee;
            if (isset($lignes[$id]['annuel'][$y])) {
                $lignes[$id]['annuel'][$y]['encaisse'] = $this->decimal($r->encaisse);
            }
        }

        // Encaissements rattachés aux factures émises N/N-1, toutes dates de paiement.
        foreach (DB::table('encaissements as e')
            ->join('factures as f', static function ($join): void {
                $join->on('f.societe_id', '=', 'e.societe_id')
                    ->on('f.numero', '=', 'e.numero_facture');
            })
            ->where('e.statut', '<>', 'rejete')->where('f.origine', 'facture')
            ->whereBetween('f.date_facture', [$premier, $dernier])
            ->select('f.societe_id')->selectRaw('YEAR(f.date_facture) AS annee')
            ->selectRaw('COALESCE(SUM(e.montant),0) AS montant')
            ->groupBy('f.societe_id')->groupByRaw('YEAR(f.date_facture)')->get() as $r) {
            $id = (int) $r->societe_id;
            $y = (int) $r->annee;
            if (isset($lignes[$id]['annuel'][$y])) {
                $lignes[$id]['annuel'][$y]['encaisse_sur_factures'] = $this->decimal($r->montant);
            }
        }

        // CA commercial signé HT par date de validation de proforma.
        foreach (DB::table('proformas')->whereBetween('date_validation', [$premier, $dernier])
            ->select('societe_id')->selectRaw('YEAR(date_validation) AS annee')
            ->selectRaw('COUNT(*) AS nombre')
            ->selectRaw('COALESCE(SUM(vente_ht + location_ht + ponctuels_ht + dispositif_humain_ht),0) AS montant')
            ->groupBy('societe_id')->groupByRaw('YEAR(date_validation)')->get() as $r) {
            $id = (int) $r->societe_id;
            $y = (int) $r->annee;
            if (isset($lignes[$id]['annuel'][$y])) {
                $lignes[$id]['annuel'][$y]['ca_signe_ht'] = $this->decimal($r->montant);
                $lignes[$id]['annuel'][$y]['proformas_validees'] = (int) $r->nombre;
            }
        }

        // Balance âgée et total dû sont tous deux calculés par la vue métier de référence.
        foreach (DB::table('v_recouvrement_clients')->select('societe_id')
            ->selectRaw('COALESCE(SUM(impaye_echu),0) AS impaye_echu')
            ->selectRaw('COALESCE(SUM(non_echu),0) AS non_echu')
            ->selectRaw('COALESCE(SUM(total_du),0) AS total_du')
            ->selectRaw('COALESCE(SUM(credit_client_disponible),0) AS credit')
            ->selectRaw('COALESCE(SUM(tranche_0_30),0) AS tranche_0_30')
            ->selectRaw('COALESCE(SUM(tranche_31_60),0) AS tranche_31_60')
            ->selectRaw('COALESCE(SUM(tranche_plus_60),0) AS tranche_plus_60')
            ->groupBy('societe_id')->get() as $r) {
            $id = (int) $r->societe_id;
            if (! isset($lignes[$id])) {
                continue;
            }
            foreach (['impaye_echu', 'non_echu', 'total_du', 'credit', 'tranche_0_30', 'tranche_31_60', 'tranche_plus_60'] as $cle) {
                $source = $cle === 'credit' ? 'credit' : $cle;
                $lignes[$id]['situation'][$cle] = $this->decimal($r->{$source});
            }
        }

        // Dettes fournisseurs à aujourd'hui (paiements disponibles sous forme de cumul).
        foreach (DB::table('fournisseurs_factures as f')->join('societes as s', 's.id', '=', 'f.societe_id')
            ->select('f.societe_id')
            ->selectRaw('COALESCE(SUM(GREATEST(f.montant_ttc - f.montant_paye, 0)),0) AS restant')
            ->selectRaw("COALESCE(SUM(CASE WHEN DATE_ADD(f.date_facture, INTERVAL COALESCE(f.delai_jours,s.delai_fournisseur_jours) DAY) < CURDATE() THEN GREATEST(f.montant_ttc - f.montant_paye,0) ELSE 0 END),0) AS retard")
            ->selectRaw("COALESCE(SUM(CASE WHEN DATE_ADD(f.date_facture, INTERVAL COALESCE(f.delai_jours,s.delai_fournisseur_jours) DAY) BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL s.alerte_fournisseur_jours DAY) THEN GREATEST(f.montant_ttc - f.montant_paye,0) ELSE 0 END),0) AS proche")
            ->groupBy('f.societe_id')->get() as $r) {
            $id = (int) $r->societe_id;
            if (isset($lignes[$id])) {
                $lignes[$id]['situation']['fournisseurs_restant'] = $this->decimal($r->restant);
                $lignes[$id]['situation']['fournisseurs_retard'] = $this->decimal($r->retard);
                $lignes[$id]['situation']['fournisseurs_proche'] = $this->decimal($r->proche);
            }
        }

        // Valeurs reçues non déposées : aucune exclusion de date, aucun rejet.
        foreach (DB::table('encaissements')->where('statut', 'recu_non_depose')
            ->select('societe_id')->selectRaw('COALESCE(SUM(montant),0) AS montant')
            ->groupBy('societe_id')->get() as $r) {
            $id = (int) $r->societe_id;
            if (isset($lignes[$id])) {
                $lignes[$id]['situation']['non_depose'] = $this->decimal($r->montant);
            }
        }

        // Encaissements récents : fenêtres relatives à aujourd'hui, indépendantes de l'année filtrée.
        foreach (DB::table('encaissements')->where('statut', '<>', 'rejete')
            ->whereBetween('date_encaissement', [$debut30, $aujourdhui])
            ->select('societe_id')
            ->selectRaw('COALESCE(SUM(CASE WHEN date_encaissement BETWEEN ? AND ? THEN montant ELSE 0 END),0) AS semaine', [$lundi, $aujourdhui])
            ->selectRaw('COALESCE(SUM(CASE WHEN date_encaissement BETWEEN ? AND ? THEN montant ELSE 0 END),0) AS precedente', [$lundiPrecedent, $dimanchePrecedent])
            ->selectRaw('COALESCE(SUM(montant),0) AS trente')
            ->groupBy('societe_id')->get() as $r) {
            $id = (int) $r->societe_id;
            if (isset($lignes[$id])) {
                $lignes[$id]['situation']['encaisse_semaine'] = $this->decimal($r->semaine);
                $lignes[$id]['situation']['encaisse_semaine_precedente'] = $this->decimal($r->precedente);
                $lignes[$id]['situation']['encaisse_30_jours'] = $this->decimal($r->trente);
            }
        }

        foreach (DB::table('clients')->select('societe_id')->selectRaw('COUNT(*) AS nombre')
            ->groupBy('societe_id')->get() as $r) {
            $id = (int) $r->societe_id;
            if (isset($lignes[$id])) {
                $lignes[$id]['compteurs']['clients'] = (int) $r->nombre;
            }
        }
        foreach (DB::table('reclamations')->whereIn('statut', ['ouverte', 'en_cours'])
            ->select('societe_id')->selectRaw('COUNT(*) AS nombre')
            ->groupBy('societe_id')->get() as $r) {
            $id = (int) $r->societe_id;
            if (isset($lignes[$id])) {
                $lignes[$id]['compteurs']['reclamations_ouvertes'] = (int) $r->nombre;
            }
        }
        foreach (DB::table('recouvrement_dossiers')
            ->whereNotNull('prochaine_relance')->where('prochaine_relance', '<=', $aujourdhui)
            ->select('societe_id')->selectRaw('COUNT(*) AS nombre')
            ->groupBy('societe_id')->get() as $r) {
            $id = (int) $r->societe_id;
            if (isset($lignes[$id])) {
                $lignes[$id]['compteurs']['relances_a_faire'] = (int) $r->nombre;
            }
        }
        foreach (DB::table('recouvrement_dossiers')
            ->whereNotNull('promesse_date')->where('promesse_date', '<', $aujourdhui)
            ->select('societe_id')->selectRaw('COUNT(*) AS nombre')
            ->groupBy('societe_id')->get() as $r) {
            $id = (int) $r->societe_id;
            if (isset($lignes[$id])) {
                $lignes[$id]['compteurs']['promesses_depassees'] = (int) $r->nombre;
            }
        }
        foreach (DB::table('resiliations')->where('nature', 'resiliation')
            ->whereBetween('date_resiliation', [$debutN, $finN])
            ->select('societe_id')->selectRaw('QUARTER(date_resiliation) AS trimestre')
            ->selectRaw('COUNT(*) AS nombre')
            ->groupBy('societe_id')->groupByRaw('QUARTER(date_resiliation)')->get() as $r) {
            $id = (int) $r->societe_id;
            $q = (int) $r->trimestre;
            if (isset($lignes[$id]) && $q >= 1 && $q <= 4) {
                $lignes[$id]['resiliations_trimestres'][$q] = (int) $r->nombre;
                $lignes[$id]['compteurs']['resiliations'] += (int) $r->nombre;
            }
        }

        // Vue de stock en lecture ; valorisation au prix d'achat, quantités éventuellement négatives.
        foreach (DB::table('v_stock_articles')->select('societe_id')
            ->selectRaw('COALESCE(SUM(stock_actuel * COALESCE(prix_achat,0)),0) AS valeur')
            ->selectRaw('SUM(CASE WHEN seuil_alerte IS NOT NULL AND stock_actuel <= seuil_alerte THEN 1 ELSE 0 END) AS sous_seuil')
            ->selectRaw('SUM(CASE WHEN stock_actuel <= 0 THEN 1 ELSE 0 END) AS rupture')
            ->selectRaw('SUM(CASE WHEN prix_achat IS NULL THEN 1 ELSE 0 END) AS non_valorises')
            ->groupBy('societe_id')->get() as $r) {
            $id = (int) $r->societe_id;
            if (isset($lignes[$id])) {
                $lignes[$id]['situation']['stock_valeur'] = $this->decimal($r->valeur);
                $lignes[$id]['compteurs']['articles_sous_seuil'] = (int) $r->sous_seuil;
                $lignes[$id]['compteurs']['articles_rupture'] = (int) $r->rupture;
                $lignes[$id]['compteurs']['articles_non_valorises'] = (int) $r->non_valorises;
            }
        }

        // Finalisation des totaux annuels par société.
        foreach ($lignes as &$ligne) {
            foreach ([$annee - 1, $annee] as $y) {
                $ref = &$ligne['annuel'][$y];
                $ref['facture_net'] = $this->difference($ref['facture_ttc'], $ref['avoirs_imputes']);
                $ref['taux_recouvrement'] = $this->pourcentage($ref['encaisse_sur_factures'], $ref['facture_net']);
                unset($ref);
            }
            $ligne['controle_du'] = $this->difference(
                $ligne['situation']['total_du'],
                $this->somme([$ligne['situation']['impaye_echu'], $ligne['situation']['non_echu']])
            );
        }
        unset($ligne);

        $total = [
            'annuel' => [$annee - 1 => $this->annuelVide(), $annee => $this->annuelVide()],
            'situation' => $this->situationVide(),
            'compteurs' => [
                'clients' => 0, 'reclamations_ouvertes' => 0,
                'relances_a_faire' => 0, 'promesses_depassees' => 0,
                'resiliations' => 0, 'articles_sous_seuil' => 0,
                'articles_rupture' => 0, 'articles_non_valorises' => 0,
            ],
            'resiliations_trimestres' => [1 => 0, 2 => 0, 3 => 0, 4 => 0],
        ];
        foreach ($lignes as $ligne) {
            foreach ([$annee - 1, $annee] as $y) {
                foreach (self::MONTANTS_ANNUELS as $cle) {
                    $total['annuel'][$y][$cle] = $this->addition($total['annuel'][$y][$cle], $ligne['annuel'][$y][$cle]);
                }
                foreach (['nombre_factures', 'proformas_validees'] as $cle) {
                    $total['annuel'][$y][$cle] += $ligne['annuel'][$y][$cle];
                }
            }
            foreach (self::MONTANTS_SITUATION as $cle) {
                $total['situation'][$cle] = $this->addition($total['situation'][$cle], $ligne['situation'][$cle]);
            }
            foreach ($total['compteurs'] as $cle => $valeur) {
                $total['compteurs'][$cle] += $ligne['compteurs'][$cle];
            }
            foreach ([1, 2, 3, 4] as $trimestre) {
                $total['resiliations_trimestres'][$trimestre] += $ligne['resiliations_trimestres'][$trimestre];
            }
        }
        foreach ([$annee - 1, $annee] as $y) {
            $total['annuel'][$y]['taux_recouvrement'] = $this->pourcentage(
                $total['annuel'][$y]['encaisse_sur_factures'], $total['annuel'][$y]['facture_net']
            );
        }
        $total['controle_du'] = $this->difference(
            $total['situation']['total_du'],
            $this->somme([$total['situation']['impaye_echu'], $total['situation']['non_echu']])
        );

        // Séries mensuelles 12 mois, par année N / N-1 ; aucune année de reprise.
        $mensuel = [];
        foreach (range(1, 12) as $m) {
            $mensuel[$m] = [
                'mois' => $m,
                'facture_n' => '0.00', 'facture_n1' => '0.00',
                'encaisse_n' => '0.00', 'encaisse_n1' => '0.00',
            ];
        }
        foreach (DB::table('factures')->where('origine', 'facture')
            ->whereBetween('date_facture', [$premier, $dernier])
            ->selectRaw('YEAR(date_facture) AS annee, MONTH(date_facture) AS mois')
            ->selectRaw('COALESCE(SUM(montant_ht + tva),0) AS total')
            ->groupByRaw('YEAR(date_facture), MONTH(date_facture)')->get() as $r) {
            $y = (int) $r->annee;
            $key = $y === $annee ? 'facture_n' : 'facture_n1';
            $mensuel[(int) $r->mois][$key] = $this->decimal($r->total);
        }
        foreach (DB::table('encaissements')->where('statut', '<>', 'rejete')
            ->whereBetween('date_encaissement', [$premier, $dernier])
            ->selectRaw('YEAR(date_encaissement) AS annee, MONTH(date_encaissement) AS mois')
            ->selectRaw('COALESCE(SUM(montant),0) AS total')
            ->groupByRaw('YEAR(date_encaissement), MONTH(date_encaissement)')->get() as $r) {
            $y = (int) $r->annee;
            $key = $y === $annee ? 'encaisse_n' : 'encaisse_n1';
            $mensuel[(int) $r->mois][$key] = $this->decimal($r->total);
        }

        return [
            'annee' => $annee,
            'date_situation' => $aujourdhui,
            'nombre_societes' => count($lignes),
            'nombre_actives' => count(array_filter($lignes, static fn(array $ligne): bool => $ligne['actif'])),
            'societes' => array_values($lignes),
            'total' => $total,
            'mensuel' => array_values($mensuel),
        ];
    }

    /** @return array<string, string|int|null> */
    private function annuelVide(): array
    {
        return [
            'facture_ttc' => '0.00', 'avoirs_imputes' => '0.00', 'facture_net' => '0.00',
            'encaisse' => '0.00', 'encaisse_sur_factures' => '0.00',
            'ca_signe_ht' => '0.00', 'nombre_factures' => 0, 'proformas_validees' => 0,
            'taux_recouvrement' => null,
        ];
    }

    /** @return array<string, string> */
    private function situationVide(): array
    {
        return array_fill_keys(self::MONTANTS_SITUATION, '0.00');
    }

    private function decimal(mixed $value): string
    {
        return (string) BigDecimal::of((string) ($value ?? '0'))->toScale(2);
    }

    private function addition(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale(2);
    }

    /** @param array<int, string> $values */
    private function somme(array $values): string
    {
        $result = '0.00';
        foreach ($values as $value) {
            $result = $this->addition($result, $value);
        }
        return $result;
    }

    private function difference(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->minus($b)->toScale(2);
    }

    private function pourcentage(string $part, string $base): ?string
    {
        if (BigDecimal::of($base)->isLessThanOrEqualTo('0')) {
            return null;
        }
        return (string) BigDecimal::of($part)->multipliedBy('100')
            ->dividedBy($base, 2, RoundingMode::HalfUp);
    }
}
