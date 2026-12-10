<?php
declare(strict_types=1);

namespace App\Services;

use Brick\Math\BigDecimal;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Statistiques fondées sur la date des écritures, sans réaffectation des paiements aux factures.
 * Toutes les requêtes sont explicitement limitées à la société active.
 */
final class StatistiquesPeriode
{
    /** @return array<string, mixed> */
    public function calculer(int $societeId, string $du, string $au): array
    {
        $utc = new DateTimeZone('UTC');
        $debut = DateTimeImmutable::createFromFormat('!Y-m-d', $du, $utc);
        $fin = DateTimeImmutable::createFromFormat('!Y-m-d', $au, $utc);
        if (! $debut || ! $fin || $du > $au) {
            throw new InvalidArgumentException('Période invalide.');
        }
        $debutLundi = $debut->modify('monday this week');
        $finLundi = $fin->modify('monday this week');
        if (intdiv((int) $debutLundi->diff($finLundi)->days, 7) >= 60) {
            throw new InvalidArgumentException('La période dépasse 60 semaines.');
        }

        $paiements = DB::table('encaissements')->where('societe_id', $societeId)
            ->whereBetween('date_encaissement', [$du, $au]);
        $factures = DB::table('factures')->where('societe_id', $societeId)
            ->whereBetween('date_facture', [$du, $au])->where('origine', 'facture');
        $avoirs = DB::table('avoirs')->where('societe_id', $societeId)
            ->whereBetween('date_avoir', [$du, $au]);

        $resumeP = (clone $paiements)->selectRaw(
            "COUNT(CASE WHEN statut <> 'rejete' THEN 1 END) AS nombre, " .
            "COALESCE(SUM(CASE WHEN statut <> 'rejete' THEN montant ELSE 0 END),0) AS total, " .
            "COUNT(CASE WHEN statut = 'rejete' THEN 1 END) AS nombre_rejete, " .
            "COALESCE(SUM(CASE WHEN statut = 'rejete' THEN montant ELSE 0 END),0) AS montant_rejete"
        )->first();
        $resumeF = (clone $factures)->selectRaw(
            'COUNT(*) AS nombre, COALESCE(SUM(montant_ht + tva),0) AS total'
        )->first();
        $resumeA = (clone $avoirs)->selectRaw(
            'COUNT(*) AS nombre, COALESCE(SUM(montant),0) AS total'
        )->first();

        $totalP = $this->decimal($resumeP?->total);
        $totalF = $this->decimal($resumeF?->total);
        $totalA = $this->decimal($resumeA?->total);

        $statuts = [];
        foreach (['credite', 'depose', 'recu_non_depose', 'rejete'] as $code) {
            $statuts[$code] = ['code' => $code, 'nombre' => 0, 'total' => '0.00'];
        }
        foreach ((clone $paiements)->select('statut')
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(montant),0) AS total')
            ->groupBy('statut')->get() as $ligne) {
            if (isset($statuts[$ligne->statut])) {
                $statuts[$ligne->statut] = [
                    'code' => (string) $ligne->statut,
                    'nombre' => (int) $ligne->nombre,
                    'total' => $this->decimal($ligne->total),
                ];
            }
        }

        // Les tableaux par mode et compte portent sur les encaissements hors rejetés uniquement.
        $modes = [];
        foreach ((clone $paiements)->where('statut', '<>', 'rejete')
            ->select('mode_paiement')
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(montant),0) AS total')
            ->groupBy('mode_paiement')->get() as $ligne) {
            $nom = trim((string) ($ligne->mode_paiement ?? ''));
            $nom = $nom === '' ? 'Non renseigné' : $nom;
            $this->ajouterRegroupement($modes, $nom, (int) $ligne->nombre, $this->decimal($ligne->total));
        }
        ksort($modes, SORT_NATURAL | SORT_FLAG_CASE);

        $comptes = [];
        foreach (DB::table('encaissements as e')
            ->leftJoin('comptes as c', static function ($join): void {
                $join->on('c.id', '=', 'e.compte_id')->on('c.societe_id', '=', 'e.societe_id');
            })
            ->where('e.societe_id', $societeId)
            ->whereBetween('e.date_encaissement', [$du, $au])
            ->where('e.statut', '<>', 'rejete')
            ->select('c.libelle')
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(e.montant),0) AS total')
            ->groupBy('c.id', 'c.libelle')->get() as $ligne) {
            $nom = trim((string) ($ligne->libelle ?? ''));
            $nom = $nom === '' ? 'Non renseigné' : $nom;
            $this->ajouterRegroupement($comptes, $nom, (int) $ligne->nombre, $this->decimal($ligne->total));
        }
        ksort($comptes, SORT_NATURAL | SORT_FLAG_CASE);

        $paiementsParSemaine = (clone $paiements)->where('statut', '<>', 'rejete')
            ->selectRaw('YEARWEEK(date_encaissement, 3) AS semaine')
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(montant),0) AS total')
            ->groupByRaw('YEARWEEK(date_encaissement, 3)')->get()->keyBy('semaine');
        $facturesParSemaine = (clone $factures)
            ->selectRaw('YEARWEEK(date_facture, 3) AS semaine')
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(montant_ht + tva),0) AS total')
            ->groupByRaw('YEARWEEK(date_facture, 3)')->get()->keyBy('semaine');
        $avoirsParSemaine = (clone $avoirs)
            ->selectRaw('YEARWEEK(date_avoir, 3) AS semaine')
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(montant),0) AS total')
            ->groupByRaw('YEARWEEK(date_avoir, 3)')->get()->keyBy('semaine');

        $semaines = [];
        $cumul = '0.00';
        $sommes = ['encaisse' => '0.00', 'facture' => '0.00', 'avoir' => '0.00'];
        $nombres = ['encaisse' => 0, 'facture' => 0, 'avoir' => 0];
        $uneSemaine = new DateInterval('P7D');
        for ($lundi = $debutLundi; $lundi <= $finLundi; $lundi = $lundi->add($uneSemaine)) {
            $cle = $lundi->format('oW'); // ISO 8601 : année ISO + semaine ISO, comme YEARWEEK(...,3).
            $p = $paiementsParSemaine->get($cle);
            $f = $facturesParSemaine->get($cle);
            $a = $avoirsParSemaine->get($cle);
            $montantP = $this->decimal($p?->total);
            $montantF = $this->decimal($f?->total);
            $montantA = $this->decimal($a?->total);
            $cumul = $this->somme($cumul, $montantP);
            $sommes['encaisse'] = $this->somme($sommes['encaisse'], $montantP);
            $sommes['facture'] = $this->somme($sommes['facture'], $montantF);
            $sommes['avoir'] = $this->somme($sommes['avoir'], $montantA);
            $nombres['encaisse'] += (int) ($p?->nombre ?? 0);
            $nombres['facture'] += (int) ($f?->nombre ?? 0);
            $nombres['avoir'] += (int) ($a?->nombre ?? 0);
            $semaines[] = [
                'cle' => $cle,
                'debut' => max($du, $lundi->format('Y-m-d')),
                'fin' => min($au, $lundi->modify('+6 days')->format('Y-m-d')),
                'encaisse' => $montantP,
                'nombre_encaisse' => (int) ($p?->nombre ?? 0),
                'facture' => $montantF,
                'nombre_facture' => (int) ($f?->nombre ?? 0),
                'avoir' => $montantA,
                'cumul_encaisse' => $cumul,
            ];
        }
        return [
            'du' => $du, 'au' => $au,
            'encaisse' => ['nombre' => (int) ($resumeP?->nombre ?? 0), 'total' => $totalP],
            'rejete' => ['nombre' => (int) ($resumeP?->nombre_rejete ?? 0), 'total' => $this->decimal($resumeP?->montant_rejete)],
            'facture' => ['nombre' => (int) ($resumeF?->nombre ?? 0), 'total' => $totalF],
            'avoir' => ['nombre' => (int) ($resumeA?->nombre ?? 0), 'total' => $totalA],
            'statuts' => array_values($statuts),
            'modes' => array_values($modes),
            'comptes' => array_values($comptes),
            'semaines' => $semaines,
            'controle' => [
                'ecart_encaisse' => $this->difference($totalP, $sommes['encaisse']),
                'ecart_facture' => $this->difference($totalF, $sommes['facture']),
                'ecart_avoir' => $this->difference($totalA, $sommes['avoir']),
                'ecart_nombre_encaisse' => (int) ($resumeP?->nombre ?? 0) - $nombres['encaisse'],
                'ecart_nombre_facture' => (int) ($resumeF?->nombre ?? 0) - $nombres['facture'],
                'ecart_nombre_avoir' => (int) ($resumeA?->nombre ?? 0) - $nombres['avoir'],
            ],
        ];
    }

    /** @param array<string, array{libelle: string, nombre: int, total: string}> $regroupements */
    private function ajouterRegroupement(array &$regroupements, string $nom, int $nombre, string $total): void
    {
        if (! isset($regroupements[$nom])) {
            $regroupements[$nom] = ['libelle' => $nom, 'nombre' => 0, 'total' => '0.00'];
        }
        $regroupements[$nom]['nombre'] += $nombre;
        $regroupements[$nom]['total'] = $this->somme($regroupements[$nom]['total'], $total);
    }

    private function decimal(mixed $valeur): string
    {
        return (string) BigDecimal::of((string) ($valeur ?? '0'))->toScale(2);
    }

    private function somme(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale(2);
    }

    private function difference(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->minus($b)->toScale(2);
    }
}
