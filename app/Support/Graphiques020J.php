<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Séries de présentation du tableau de bord de la société active.
 * Les données financières ne sont jamais calculées pour un profil non habilité.
 * L'agrégation est faite par MySQL ; seuls 12 points par année arrivent au navigateur.
 * Les chaînes DECIMAL sont conservées jusqu'au rendu graphique (approximation visuelle).
 */
final class Graphiques020J
{
    /** @return list<array{mois:int,facture_n:string,facture_n1:string,encaisse_n:string,encaisse_n1:string}> */
    public static function mensuelSociete(User $user, int $annee): array
    {
        if (! AccesComptable::voir($user)) {
            return [];
        }
        if ($annee < 2001 || $annee > 2100) {
            return [];
        }
        $id = SocieteActive::id($user);
        $debut = sprintf('%04d-01-01', $annee - 1);
        $fin = sprintf('%04d-12-31', $annee);

        $serie = [];
        foreach (range(1, 12) as $mois) {
            $serie[$mois] = [
                'mois' => $mois, 'facture_n' => '0.00', 'facture_n1' => '0.00',
                'encaisse_n' => '0.00', 'encaisse_n1' => '0.00',
            ];
        }
        $factures = DB::table('factures')->where('societe_id', $id)
            ->where('origine', 'facture')->whereBetween('date_facture', [$debut, $fin])
            ->selectRaw('YEAR(date_facture) AS annee, MONTH(date_facture) AS mois')
            ->selectRaw('COALESCE(SUM(montant_ht + tva),0) AS total')
            ->groupByRaw('YEAR(date_facture), MONTH(date_facture)')->get();
        foreach ($factures as $ligne) {
            $mois = (int) $ligne->mois;
            if (! isset($serie[$mois])) { continue; }
            $cle = (int) $ligne->annee === $annee ? 'facture_n' : 'facture_n1';
            $serie[$mois][$cle] = (string) $ligne->total;
        }
        $encaissements = DB::table('encaissements')->where('societe_id', $id)
            ->where('statut', '<>', 'rejete')->whereBetween('date_encaissement', [$debut, $fin])
            ->selectRaw('YEAR(date_encaissement) AS annee, MONTH(date_encaissement) AS mois')
            ->selectRaw('COALESCE(SUM(montant),0) AS total')
            ->groupByRaw('YEAR(date_encaissement), MONTH(date_encaissement)')->get();
        foreach ($encaissements as $ligne) {
            $mois = (int) $ligne->mois;
            if (! isset($serie[$mois])) { continue; }
            $cle = (int) $ligne->annee === $annee ? 'encaisse_n' : 'encaisse_n1';
            $serie[$mois][$cle] = (string) $ligne->total;
        }
        return array_values($serie);
    }
}
