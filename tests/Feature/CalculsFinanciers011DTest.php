<?php
declare(strict_types=1);

namespace Tests\Feature;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use stdClass;
use Tests\TestCase;

/**
 * 011-D : tests de caractérisation des règles V2 sur MySQL 8.
 * Pas de RefreshDatabase, de DDL, de migrations ni de modification des vues.
 * Toutes les lignes sont créées dans une transaction annulée en tearDown.
 * Les attentes sont des montants DECIMAL exacts ; aucun float.
 */
final class CalculsFinanciers011DTest extends TestCase
{
    private bool $transactionOuverte = false;
    private int $societeId;
    private int $clientId;
    private DateTimeImmutable $aujourdhui;

    protected function setUp(): void
    {
        parent::setUp();

        $configuration = config('database.connections.mysql');
        if (config('app.env') !== 'testing'
            || config('database.default') !== 'mysql'
            || ! is_array($configuration)
            || (string) ($configuration['database'] ?? '') !== 'fortitude_test'
            || (string) ($configuration['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($configuration['port'] ?? '') !== '3307'
            || ! in_array((string) ($configuration['host'] ?? ''), ['127.0.0.1', 'localhost'], true)) {
            throw new LogicException('ARRÊT : configuration de tests différente de fortitude_test.');
        }

        $connexion = DB::connection('mysql');
        $reel = $connexion->selectOne(
            'SELECT DATABASE() AS base_courante, CURRENT_USER() AS utilisateur_courant, '
            .'VERSION() AS version_mysql, CURDATE() AS date_mysql'
        );
        $base = (string) ($reel->base_courante ?? '');
        $utilisateur = (string) ($reel->utilisateur_courant ?? '');
        $version = (string) ($reel->version_mysql ?? '');
        if ($base !== 'fortitude_test' || ! str_starts_with($utilisateur, 'fortitude_test_user@')
            || ! str_contains($version, '8.0.')) {
            throw new LogicException('ARRÊT : connexion réelle ou version MySQL non conforme.');
        }
        foreach (['societes','clients','factures','encaissements','avoirs'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                throw new LogicException('ARRÊT : table manquante : '.$table);
            }
        }
        $vues = $connexion->selectOne(
            "SELECT COUNT(*) AS nombre FROM information_schema.VIEWS "
            ."WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('v_factures_calc', 'v_recouvrement_clients')"
        );
        if ((int) ($vues->nombre ?? 0) !== 2) {
            throw new LogicException('ARRÊT : vues financières V2 absentes.');
        }
        $this->aujourdhui = new DateTimeImmutable((string) $reel->date_mysql);

        $connexion->beginTransaction();
        $this->transactionOuverte = true;
        $this->societeId = (int) DB::table('societes')->insertGetId([
            'code' => 'Q011D','nom' => 'Societe de recette V2','delai_client_jours' => 30,
            'actif' => 1,
        ]);
        $this->clientId = (int) DB::table('clients')->insertGetId([
            'societe_id' => $this->societeId,
            'code' => 'QA011D', 'nom' => 'Client de recette financiere',
        ]);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->transactionOuverte) {
                $connexion = DB::connection('mysql');
                while ($connexion->transactionLevel() > 0) {
                    $connexion->rollBack();
                }
            }
        } finally {
            $this->transactionOuverte = false;
            parent::tearDown();
        }
    }

    private function jour(int $decalage): string
    {
        return $this->aujourdhui->modify(sprintf('%+d days', $decalage))->format('Y-m-d');
    }

    private function facture(string $numero, string $ht, string $tva, int $joursAvant = 10,
        ?int $delai = null, string $origine = 'facture', ?int $societe = null,
        ?int $client = null): int
    {
        return (int) DB::table('factures')->insertGetId([
            'societe_id' => $societe ?? $this->societeId,
            'numero' => $numero,
            'date_facture' => $this->jour(-$joursAvant),
            'client_id' => $client ?? $this->clientId,
            'montant_ht' => $ht,
            'tva' => $tva,
            'delai_jours' => $delai,
            'origine' => $origine,
        ]);
    }

    private function paiement(string $numero, string $montant, string $statut,
        ?int $societe = null): void
    {
        DB::table('encaissements')->insert([
            'societe_id' => $societe ?? $this->societeId,
            'date_encaissement' => $this->jour(0),
            'numero_facture' => $numero,
            'montant' => $montant,
            'statut' => $statut,
        ]);
    }

    private function avoir(string $numero, string $montant, ?string $factureNumero = null): void
    {
        DB::table('avoirs')->insert([
            'societe_id' => $this->societeId,
            'client_id' => $this->clientId,
            'numero' => $numero,
            'date_avoir' => $this->jour(0),
            'facture_numero' => $factureNumero,
            'montant' => $montant,
        ]);
    }

    private function ligne(string $numero, ?int $societe = null): stdClass
    {
        $ligne = DB::table('v_factures_calc')
            ->where('societe_id', $societe ?? $this->societeId)
            ->where('numero', $numero)->first();
        self::assertNotNull($ligne, 'Facture absente de la vue v_factures_calc : '.$numero);
        return $ligne;
    }

    private function situation(): stdClass
    {
        $ligne = DB::table('v_recouvrement_clients')
            ->where('societe_id', $this->societeId)
            ->where('client_id', $this->clientId)->first();
        self::assertNotNull($ligne, 'Client absent de la vue v_recouvrement_clients.');
        return $ligne;
    }

    private function assertMontant(string $attendu, mixed $actuel): void
    {
        self::assertSame(
            (string) BigDecimal::of($attendu)->toScale(2),
            (string) BigDecimal::of((string) $actuel)->toScale(2)
        );
    }

    public function test_ttc_echeance_par_defaut_et_facture_en_cours(): void
    {
        $this->facture('D-001', '100000.05', '20000.01');
        $f = $this->ligne('D-001');
        $this->assertMontant('120000.06', $f->ttc);
        $this->assertMontant('120000.06', $f->reste_net);
        self::assertSame($this->jour(20), (string) $f->echeance);
        self::assertSame('en_cours', $f->statut);
        self::assertNull($f->tranche);
    }

    public function test_paiements_non_rejetes_et_partiels(): void
    {
        $this->facture('D-002', '100000.00', '20000.00');
        $this->paiement('D-002','40000.00','recu_non_depose');
        $this->paiement('D-002','10000.00','credite');
        $this->paiement('D-002','12000.00','rejete');
        $f = $this->ligne('D-002');
        $this->assertMontant('50000.00',$f->encaisse);
        $this->assertMontant('70000.00',$f->reste_net);
    }

    public function test_avoir_rattache_reduit_uniquement_sa_facture(): void
    {
        $this->facture('D-003A','1000.00','200.00');
        $this->facture('D-003B','1000.00','200.00');
        $this->avoir('AV-D-003','150.00','D-003A');
        $a = $this->ligne('D-003A');
        $b = $this->ligne('D-003B');
        $this->assertMontant('150.00',$a->avoirs_facture);
        $this->assertMontant('1050.00',$a->reste_net);
        $this->assertMontant('1200.00',$b->reste_net);
    }

    public function test_avoir_global_sur_factures_anciennes_en_premier(): void
    {
        $this->facture('D-004-ANCIENNE','100.00','0.00',20);
        $this->facture('D-004-RECENTE','100.00','0.00',5);
        $this->avoir('AV-D-004','150.00');
        $ancienne = $this->ligne('D-004-ANCIENNE');
        $recente = $this->ligne('D-004-RECENTE');
        $this->assertMontant('100.00',$ancienne->credit_global_impute);
        $this->assertMontant('0.00',$ancienne->reste_net);
        $this->assertMontant('50.00',$recente->credit_global_impute);
        $this->assertMontant('50.00',$recente->reste_net);
        $this->assertMontant('0.00',$this->situation()->credit_client_disponible);
    }

    public function test_trop_percu_se_reporte_sur_la_facture_suivante(): void
    {
        $this->facture('D-005-ANCIENNE','100.00','0.00',20);
        $this->facture('D-005-RECENTE','80.00','0.00',5);
        $this->paiement('D-005-ANCIENNE','130.00','credite');
        $ancienne = $this->ligne('D-005-ANCIENNE');
        $recente = $this->ligne('D-005-RECENTE');
        $this->assertMontant('-30.00',$ancienne->reste_net);
        self::assertSame('credit_client',$ancienne->statut);
        $this->assertMontant('30.00',$recente->credit_global_impute);
        $this->assertMontant('50.00',$recente->reste_net);
        $this->assertMontant('0.00',$this->situation()->credit_client_disponible);
    }

    public function test_recouvrement_distingue_echu_non_echu_et_balance_agee(): void
    {
        $this->facture('D-006-ECHUE','200.00','0.00',75);
        $this->facture('D-006-COURANTE','300.00','0.00',5);
        $e = $this->ligne('D-006-ECHUE');
        self::assertSame('en_retard',$e->statut);
        self::assertSame('plus_60',$e->tranche);
        $r = $this->situation();
        $this->assertMontant('200.00',$r->impaye_echu);
        $this->assertMontant('300.00',$r->non_echu);
        $this->assertMontant('500.00',$r->total_du);
        $this->assertMontant('200.00',$r->tranche_plus_60);
        $this->assertMontant('0.00',$r->tranche_0_30);
        $this->assertMontant('0.00',$r->tranche_31_60);
        self::assertSame(1,(int)$r->nb_factures_echues);
        self::assertSame(1,(int)$r->nb_factures_en_cours);
    }

    public function test_echeance_du_jour_n_est_pas_en_retard(): void
    {
        $this->facture('D-007','100.00','0.00',30);
        $f = $this->ligne('D-007');
        self::assertSame($this->jour(0),(string)$f->echeance);
        self::assertSame('en_cours',$f->statut);
        $this->assertMontant('0.00',$this->situation()->impaye_echu);
        $this->assertMontant('100.00',$this->situation()->non_echu);
    }

    public function test_reprise_sage_reste_dans_la_dette_mais_pas_dans_le_facture_emis(): void
    {
        $this->facture('D-008-FACTURE','100.00','20.00',90);
        $this->facture('D-008-REPRISE','200.00','0.00',90,null,'reprise_solde');
        $r = $this->situation();
        $this->assertMontant('320.00',$r->total_du);
        $this->assertMontant('320.00',$r->impaye_echu);
        // Vérifie l'indicateur métier à partir de la règle d'exclusion V2 ;
        // la cohérence avec tous les services de reporting sera testée séparément.
        $emis = DB::table('factures')->where('societe_id',$this->societeId)
            ->where('origine','facture')
            ->selectRaw('SUM(montant_ht + tva) AS ttc_emis')->first();
        $this->assertMontant('120.00',$emis->ttc_emis);
        self::assertSame('reprise_solde',$this->ligne('D-008-REPRISE')->origine);
    }

    public function test_encaissement_avant_facture_est_relie_apres_sa_creation(): void
    {
        $this->paiement('D-009-ABSENTE','45.00','depose');
        self::assertNull(DB::table('v_factures_calc')->where('societe_id',$this->societeId)
            ->where('numero','D-009-ABSENTE')->first());
        $this->facture('D-009-ABSENTE','100.00','0.00');
        $f = $this->ligne('D-009-ABSENTE');
        $this->assertMontant('45.00',$f->encaisse);
        $this->assertMontant('55.00',$f->reste_net);
    }

    public function test_numero_de_facture_identique_dans_deux_societes_sans_melange(): void
    {
        $autreSociete = (int) DB::table('societes')->insertGetId([
            'code'=>'Q011D-B','nom'=>'Seconde societe de recette','actif'=>1,
        ]);
        $autreClient = (int) DB::table('clients')->insertGetId([
            'societe_id'=>$autreSociete,'code'=>'QB011D','nom'=>'Autre client',
        ]);
        $this->facture('D-010','100.00','0.00');
        $this->facture('D-010','200.00','0.00',10,null,'facture',$autreSociete,$autreClient);
        $this->paiement('D-010','70.00','credite',$autreSociete);
        $this->assertMontant('0.00',$this->ligne('D-010')->encaisse);
        $this->assertMontant('100.00',$this->ligne('D-010')->reste_net);
        $this->assertMontant('70.00',$this->ligne('D-010',$autreSociete)->encaisse);
        $this->assertMontant('130.00',$this->ligne('D-010',$autreSociete)->reste_net);
    }

    public function test_avoir_global_sans_facture_reste_credit_disponible(): void
    {
        $this->avoir('AV-D-011','90.00');
        $r = $this->situation();
        $this->assertMontant('90.00',$r->credit_client_disponible);
        $this->assertMontant('0.00',$r->total_du);
    }
}
