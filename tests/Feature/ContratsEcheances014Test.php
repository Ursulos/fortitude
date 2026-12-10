<?php
declare(strict_types=1);
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;
final class ContratsEcheances014Test extends TestCase
{
    private bool $transactionOuverte = false;
    private int $societeA;
    private int $societeB;
    private User $direction;
    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || !is_array($c) || ($c['database'] ?? '') !== 'fortitude_test'
            || ($c['username'] ?? '') !== 'fortitude_test_user'
            || (string)($c['port'] ?? '') !== '3307'
            || !in_array($c['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            throw new LogicException('ARRÊT : tests 014 réservés à fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || !str_starts_with((string)($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : connexion MySQL non autorisée.');
        }
        foreach (['contrats_clients', 'echeances_contrat', 'proformas', 'factures',
            'opportunites', 'sites_clients', 'audit_log'] as $table) {
            if (!Schema::hasTable($table)) { throw new LogicException('Migration 014/013/012 absente : '.$table); }
        }
        DB::beginTransaction(); $this->transactionOuverte = true;
        $this->societeA = (int)DB::table('societes')->insertGetId(['code' => 'T014A', 'nom' => 'Société 014 A', 'actif' => 1]);
        $this->societeB = (int)DB::table('societes')->insertGetId(['code' => 'T014B', 'nom' => 'Société 014 B', 'actif' => 1]);
        $uid = (int)DB::table('users')->insertGetId([
            'nom' => 'Direction 014', 'email' => 'direction014@example.test',
            'password_hash' => password_hash('FortitudeTest014!2026', PASSWORD_ARGON2ID),
            'acces_groupe' => 'aucun', 'actif' => 1,
        ]);
        DB::table('user_societes')->insert(['user_id' => $uid, 'societe_id' => $this->societeA, 'role' => 'direction']);
        $this->direction = User::query()->findOrFail($uid);
    }
    protected function tearDown(): void
    {
        try { if ($this->transactionOuverte) { while (DB::transactionLevel() > 0) { DB::rollBack(); } } }
        finally { $this->transactionOuverte = false; parent::tearDown(); }
    }
    private function connecter(): void
    {
        $this->actingAs($this->direction)->withSession([
            'societe_active_id' => $this->societeA,
            'fortitude_mfa_user_id' => $this->direction->id,
        ]);
    }
    private function client(int $societe, string $code): int
    {
        return (int)DB::table('clients')->insertGetId(['societe_id' => $societe, 'code' => $code, 'nom' => 'Client '.$code]);
    }
    private function formulaire(int $client, array $extra = []): array
    {
        return array_merge([
            'reference' => 'CTR-014-'.substr((string)$client, 0, 10),
            'objet' => 'Télésurveillance', 'client_id' => $client,
            'date_debut' => '2026-01-31', 'periodicite' => 'mensuel',
            'montant_ht_previsionnel' => '125000.50',
        ], $extra);
    }
    private function contrat(int $societe, int $client, array $extra = []): int
    {
        return (int)DB::table('contrats_clients')->insertGetId(array_merge([
            'societe_id' => $societe, 'client_id' => $client,
            'reference' => 'T014-'.(string)$client, 'objet' => 'Contrat test',
            'statut' => 'actif', 'date_debut' => '2026-01-31',
            'periodicite' => 'mensuel', 'montant_ht_previsionnel' => '125000.50',
        ], $extra));
    }
    public function test_liste_accessible_sans_contrat(): void
    {
        $this->connecter(); $this->get('/contrats')->assertOk()->assertSee('Contrats et échéances');
    }
    public function test_creation_brouillon_et_audit(): void
    {
        $client = $this->client($this->societeA, 'T014CA'); $this->connecter();
        $this->post('/contrats', $this->formulaire($client))->assertRedirect();
        self::assertSame('brouillon', DB::table('contrats_clients')->where('societe_id', $this->societeA)->value('statut'));
        self::assertSame('125000.50', (string)DB::table('contrats_clients')->where('societe_id', $this->societeA)->value('montant_ht_previsionnel'));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'contrats_clients')->count());
    }
    public function test_refuse_client_autre_societe(): void
    {
        $client = $this->client($this->societeB, 'T014CB'); $this->connecter();
        $this->post('/contrats', $this->formulaire($client))->assertSessionHasErrors('client_id');
    }
    public function test_refuse_site_autre_client(): void
    {
        $clientA = $this->client($this->societeA, 'T014CC');
        $clientB = $this->client($this->societeA, 'T014CD');
        $site = (int)DB::table('sites_clients')->insertGetId([
            'societe_id' => $this->societeA, 'client_id' => $clientB, 'code' => 'ST014', 'nom' => 'Site B']);
        $this->connecter();
        $this->post('/contrats', $this->formulaire($clientA, ['site_client_id' => $site]))
            ->assertSessionHasErrors('site_client_id');
    }
    public function test_refuse_proforma_autre_client(): void
    {
        $clientA = $this->client($this->societeA, 'T014CE');
        $clientB = $this->client($this->societeA, 'T014CF');
        $proforma = (int)DB::table('proformas')->insertGetId([
            'societe_id' => $this->societeA, 'client_id' => $clientB, 'date_validation' => '2026-10-01']);
        $this->connecter();
        $this->post('/contrats', $this->formulaire($clientA, ['proforma_id' => $proforma]))
            ->assertSessionHasErrors('proforma_id');
    }
    public function test_lecture_autre_societe_refusee(): void
    {
        $clientB = $this->client($this->societeB, 'T014CG');
        $contratB = $this->contrat($this->societeB, $clientB);
        $this->connecter(); $this->get('/contrats/'.$contratB)->assertNotFound();
        $this->post('/contrats/'.$contratB.'/planifier')->assertNotFound();
    }
    public function test_lecture_groupe_ne_peut_ecrire(): void
    {
        $clientA = $this->client($this->societeA, 'T014CH');
        $contrat = $this->contrat($this->societeA, $clientA);
        DB::table('users')->where('id', $this->direction->id)->update(['acces_groupe' => 'lecture']);
        $this->direction->refresh(); $this->connecter();
        $this->get('/contrats/'.$contrat)->assertOk();
        $this->post('/contrats/'.$contrat.'/planifier')->assertForbidden();
        $this->post('/contrats', $this->formulaire($clientA))->assertForbidden();
    }
    public function test_brouillon_ne_planifie_pas(): void
    {
        $client = $this->client($this->societeA, 'T014CI');
        $contrat = $this->contrat($this->societeA, $client, ['statut' => 'brouillon']);
        $this->connecter(); $this->post('/contrats/'.$contrat.'/planifier')->assertSessionHasErrors('contrat');
        self::assertSame(0, DB::table('echeances_contrat')->count());
    }
    public function test_active_genere_12_echeances_sans_float(): void
    {
        $client = $this->client($this->societeA, 'T014CJ');
        $contrat = $this->contrat($this->societeA, $client);
        $this->connecter(); $this->post('/contrats/'.$contrat.'/planifier')->assertRedirect();
        self::assertSame(12, DB::table('echeances_contrat')->where('contrat_id', $contrat)->count());
        $premiere = DB::table('echeances_contrat')->where('contrat_id', $contrat)->orderBy('numero_periode')->first();
        self::assertSame('2026-01-31', $premiere->date_debut_periode);
        self::assertSame('2026-02-27', $premiere->date_fin_periode);
        self::assertSame('125000.50', (string)$premiere->montant_ht_previsionnel);
    }
    public function test_deux_generations_ne_creent_pas_de_doublon(): void
    {
        $client = $this->client($this->societeA, 'T014CK');
        $contrat = $this->contrat($this->societeA, $client, ['date_fin' => '2026-04-15']);
        $this->connecter();
        $this->post('/contrats/'.$contrat.'/planifier')->assertRedirect();
        $this->post('/contrats/'.$contrat.'/planifier')->assertRedirect();
        self::assertSame(3, DB::table('echeances_contrat')->where('contrat_id', $contrat)->count());
        self::assertSame('2026-04-15', DB::table('echeances_contrat')
            ->where('contrat_id', $contrat)->orderByDesc('numero_periode')->value('date_fin_periode'));
    }
    public function test_echeance_pret_a_controler_idempotent(): void
    {
        $client = $this->client($this->societeA, 'T014CL');
        $contrat = $this->contrat($this->societeA, $client, ['date_fin' => '2026-01-31']);
        $this->connecter(); $this->post('/contrats/'.$contrat.'/planifier')->assertRedirect();
        $ligne = (int)DB::table('echeances_contrat')->where('contrat_id', $contrat)->value('id');
        $this->patch('/contrats/'.$contrat.'/echeances/'.$ligne.'/preparer')->assertRedirect();
        $audit = DB::table('audit_log')->where('table_name', 'echeances_contrat')->count();
        $this->patch('/contrats/'.$contrat.'/echeances/'.$ligne.'/preparer')->assertRedirect();
        self::assertSame($audit, DB::table('audit_log')->where('table_name', 'echeances_contrat')->count());
        self::assertSame('prete_a_controler', DB::table('echeances_contrat')->where('id', $ligne)->value('statut'));
    }
    public function test_mauvais_contrat_echeance_refuse(): void
    {
        $client = $this->client($this->societeA, 'T014CM');
        $c1 = $this->contrat($this->societeA, $client, ['reference' => 'T014C1']);
        $c2 = $this->contrat($this->societeA, $client, ['reference' => 'T014C2']);
        $this->connecter(); $this->post('/contrats/'.$c1.'/planifier')->assertRedirect();
        $ligne = (int)DB::table('echeances_contrat')->where('contrat_id', $c1)->value('id');
        $this->patch('/contrats/'.$c2.'/echeances/'.$ligne.'/preparer')->assertNotFound();
    }
    public function test_aucune_ecriture_dans_les_pieces_financieres_v2(): void
    {
        $client = $this->client($this->societeA, 'T014CN');
        $proforma = (int)DB::table('proformas')->insertGetId([
            'societe_id' => $this->societeA, 'client_id' => $client,
            'date_validation' => '2026-10-20', 'vente_ht' => '76000.00']);
        $this->connecter();
        $this->post('/contrats', $this->formulaire($client, ['proforma_id' => $proforma]))->assertRedirect();
        $contrat = (int)DB::table('contrats_clients')->where('societe_id', $this->societeA)->value('id');
        $this->patch('/contrats/'.$contrat.'/statut', ['statut' => 'actif'])->assertRedirect();
        $this->post('/contrats/'.$contrat.'/planifier')->assertRedirect();
        self::assertSame(0, DB::table('factures')->where('societe_id', $this->societeA)->count());
        self::assertSame(1, DB::table('proformas')->where('societe_id', $this->societeA)->count());
        self::assertSame('76000.00', (string)DB::table('proformas')->where('id', $proforma)->value('vente_ht'));
    }
    public function test_statuts_controles_et_audites(): void
    {
        $client = $this->client($this->societeA, 'T014CO');
        $contrat = $this->contrat($this->societeA, $client, ['statut' => 'brouillon']);
        $this->connecter();
        $this->patch('/contrats/'.$contrat.'/statut', ['statut' => 'clos'])->assertSessionHasErrors('statut');
        $this->patch('/contrats/'.$contrat.'/statut', ['statut' => 'actif'])->assertRedirect();
        $this->patch('/contrats/'.$contrat.'/statut', ['statut' => 'suspendu'])->assertRedirect();
        $this->patch('/contrats/'.$contrat.'/statut', ['statut' => 'clos'])->assertRedirect();
        self::assertSame('clos', DB::table('contrats_clients')->where('id', $contrat)->value('statut'));
        self::assertSame(3, DB::table('audit_log')->where('table_name', 'contrats_clients')->count());
    }
    public function test_contrat_rejette_proforma_autre_societe(): void
    {
        $client = $this->client($this->societeA, 'T014CP');
        $clientB = $this->client($this->societeB, 'T014CQ');
        $proformaB = (int)DB::table('proformas')->insertGetId([
            'societe_id' => $this->societeB, 'client_id' => $clientB, 'date_validation' => '2026-10-01']);
        $this->connecter();
        $this->post('/contrats', $this->formulaire($client, ['proforma_id' => $proformaB]))
            ->assertSessionHasErrors('proforma_id');
    }
}
