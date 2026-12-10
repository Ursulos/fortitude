<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Support\TableauTresorerie;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

final class Tresorerie016Test extends TestCase
{
    private bool $transactionOuverte = false;
    private int $societeA;
    private int $societeB;
    private User $direction;

    protected function setUp(): void
    {
        parent::setUp();
        $config = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || !is_array($config) || ($config['database'] ?? '') !== 'fortitude_test'
            || ($config['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($config['port'] ?? '') !== '3307'
            || !in_array($config['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            throw new LogicException('ARRÊT : tests 016 strictement réservés à fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || !str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : connexion réelle SQL de test non reconnue.');
        }
        foreach (['previsions_tresorerie', 'societes', 'users', 'user_societes',
            'encaissements', 'fournisseurs_factures', 'audit_log', 'factures'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new LogicException('Migration ou table nécessaire absente : '.$table);
            }
        }
        DB::beginTransaction();
        $this->transactionOuverte = true;
        $this->societeA = (int) DB::table('societes')->insertGetId([
            'code' => 'T016A', 'nom' => 'Société 016 A', 'actif' => 1,
        ]);
        $this->societeB = (int) DB::table('societes')->insertGetId([
            'code' => 'T016B', 'nom' => 'Société 016 B', 'actif' => 1,
        ]);
        $uid = (int) DB::table('users')->insertGetId([
            'nom' => 'Direction 016', 'email' => 'direction016@example.test',
            'password_hash' => password_hash('FortitudeTest016!2026', PASSWORD_ARGON2ID),
            'acces_groupe' => 'aucun', 'actif' => 1,
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $uid, 'societe_id' => $this->societeA, 'role' => 'direction',
        ]);
        $this->direction = User::query()->findOrFail($uid);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->transactionOuverte) {
                while (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
            }
        } finally {
            $this->transactionOuverte = false;
            parent::tearDown();
        }
    }

    private function connecter(): void
    {
        $this->actingAs($this->direction)->withSession([
            'societe_active_id' => $this->societeA,
            'fortitude_mfa_user_id' => $this->direction->id,
        ]);
    }

    private function dateDans(int $jours): string
    {
        return CarbonImmutable::today()->addDays($jours)->toDateString();
    }

    private function formulaire(array $extra = []): array
    {
        return array_merge([
            'reference' => 'TR016-01', 'libelle' => 'Règlement attendu',
            'sens' => 'entree', 'date_prevue' => $this->dateDans(3),
            'montant_previsionnel' => '125000.00', 'fiabilite' => 'probable',
        ], $extra);
    }

    private function prevision(int $societe, string $reference, string $sens,
        string $montant, int $jours, string $statut = 'active'): int
    {
        return (int) DB::table('previsions_tresorerie')->insertGetId([
            'societe_id' => $societe, 'reference' => $reference,
            'libelle' => 'Prévision de recette', 'sens' => $sens,
            'date_prevue' => $this->dateDans($jours), 'montant_previsionnel' => $montant,
            'fiabilite' => 'probable', 'statut' => $statut,
        ]);
    }

    public function test_page_disponible_sans_prevision(): void
    {
        $this->connecter();
        $this->get('/tresorerie')->assertOk()->assertSee('Trésorerie');
    }

    public function test_creation_et_audit(): void
    {
        $this->connecter();
        $this->post('/tresorerie/previsions', $this->formulaire())->assertRedirect();
        self::assertSame(1, DB::table('previsions_tresorerie')->where('societe_id', $this->societeA)->count());
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'previsions_tresorerie')->count());
    }

    public function test_reference_identique_dans_deux_societes_autorisee(): void
    {
        $this->prevision($this->societeB, 'TR016-01', 'sortie', '10.00', 3);
        $this->connecter();
        $this->post('/tresorerie/previsions', $this->formulaire())->assertRedirect();
        self::assertSame(2, DB::table('previsions_tresorerie')->where('reference', 'TR016-01')->count());
    }

    public function test_reference_dupliquee_dans_la_meme_societe_refusee(): void
    {
        $this->prevision($this->societeA, 'TR016-01', 'entree', '10.00', 3);
        $this->connecter();
        $this->post('/tresorerie/previsions', $this->formulaire())->assertSessionHasErrors('reference');
    }

    public function test_montant_negatif_et_zero_refuses(): void
    {
        $this->connecter();
        $this->post('/tresorerie/previsions', $this->formulaire(['montant_previsionnel' => '-1.00']))
            ->assertSessionHasErrors('montant_previsionnel');
        $this->post('/tresorerie/previsions', $this->formulaire(['montant_previsionnel' => '0.00']))
            ->assertSessionHasErrors('montant_previsionnel');
    }

    public function test_groupe_lecture_consulte_sans_ecrire(): void
    {
        DB::table('users')->where('id', $this->direction->id)->update(['acces_groupe' => 'lecture']);
        $this->direction->refresh();
        $this->connecter();
        $this->get('/tresorerie')->assertOk();
        $this->post('/tresorerie/previsions', $this->formulaire())->assertForbidden();
    }

    public function test_role_stock_ne_peut_consulter(): void
    {
        DB::table('user_societes')->where('user_id', $this->direction->id)->update(['role' => 'stock']);
        $this->connecter();
        $this->get('/tresorerie')->assertForbidden();
    }

    public function test_annulation_avec_audit_et_pas_de_double_annulation(): void
    {
        $id = $this->prevision($this->societeA, 'T016C', 'entree', '100.00', 3);
        $this->connecter();
        $this->patch('/tresorerie/previsions/'.$id.'/annuler')->assertRedirect();
        self::assertSame('annulee', DB::table('previsions_tresorerie')->where('id', $id)->value('statut'));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'previsions_tresorerie')
            ->where('action', 'update')->count());
        $this->patch('/tresorerie/previsions/'.$id.'/annuler')->assertSessionHasErrors('statut');
    }

    public function test_prevision_d_autre_societe_inaccessible_et_non_modifiable(): void
    {
        $id = $this->prevision($this->societeB, 'T016B', 'entree', '500.00', 3);
        $this->connecter();
        $this->patch('/tresorerie/previsions/'.$id.'/annuler')->assertNotFound();
        self::assertSame('active', DB::table('previsions_tresorerie')->where('id', $id)->value('statut'));
    }

    public function test_horizons_cumulatifs_montants_exacts(): void
    {
        $this->prevision($this->societeA, 'T016H1', 'entree', '100.10', 1);
        $this->prevision($this->societeA, 'T016H2', 'sortie', '20.05', 6);
        $this->prevision($this->societeA, 'T016H3', 'entree', '75.00', 20);
        $this->prevision($this->societeA, 'T016H4', 'sortie', '10.00', 80);
        $resultat = app(TableauTresorerie::class)->horizons($this->societeA);
        self::assertSame('80.05', $resultat[7]['net']);
        self::assertSame('155.05', $resultat[30]['net']);
        self::assertSame('145.05', $resultat[90]['net']);
    }

    public function test_previsions_annulees_et_en_retard_exclues_des_horizons(): void
    {
        $this->prevision($this->societeA, 'T016P1', 'entree', '100.00', -1);
        $this->prevision($this->societeA, 'T016P2', 'entree', '100.00', 1, 'annulee');
        $resultat = app(TableauTresorerie::class)->horizons($this->societeA);
        self::assertSame('0.00', $resultat[7]['net']);
        $constat = app(TableauTresorerie::class)->constat($this->societeA);
        self::assertSame(1, $constat['previsions_en_retard']);
    }

    public function test_encaissement_rejete_non_compte_et_non_depose_signale(): void
    {
        DB::table('encaissements')->insert([
            ['societe_id' => $this->societeA, 'date_encaissement' => $this->dateDans(0),
                'montant' => '300.00', 'statut' => 'rejete'],
            ['societe_id' => $this->societeA, 'date_encaissement' => $this->dateDans(0),
                'montant' => '80.00', 'statut' => 'recu_non_depose'],
        ]);
        $constat = app(TableauTresorerie::class)->constat($this->societeA);
        self::assertSame('80.00', $constat['encaissements']);
        self::assertSame('80.00', $constat['non_deposes']);
    }

    public function test_dette_fournisseur_non_incluse_automatiquement_dans_previsions(): void
    {
        DB::table('fournisseurs_factures')->insert([
            'societe_id' => $this->societeA, 'reference' => 'FS016',
            'fournisseur' => 'Prestataire de test', 'date_facture' => $this->dateDans(-5),
            'montant_ttc' => '1000.00', 'montant_paye' => '400.00',
        ]);
        $constat = app(TableauTresorerie::class)->constat($this->societeA);
        self::assertSame('600.00', $constat['dette_fournisseurs']);
        $horizons = app(TableauTresorerie::class)->horizons($this->societeA);
        self::assertSame('0.00', $horizons[30]['sorties']);
    }

    public function test_aucune_ecriture_financiere_v2_lors_creation(): void
    {
        $this->connecter();
        $this->post('/tresorerie/previsions', $this->formulaire())->assertRedirect();
        self::assertSame(0, DB::table('factures')->where('societe_id', $this->societeA)->count());
        self::assertSame(0, DB::table('encaissements')->where('societe_id', $this->societeA)->count());
        self::assertSame(0, DB::table('fournisseurs_factures')->where('societe_id', $this->societeA)->count());
    }
}
