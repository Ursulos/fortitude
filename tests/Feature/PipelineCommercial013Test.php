<?php
declare(strict_types=1);
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;
final class PipelineCommercial013Test extends TestCase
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
            || !in_array($c['host'] ?? '', ['127.0.0.1','localhost'], true)) {
            throw new LogicException('ARRÊT : tests réservés à fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || !str_starts_with((string)($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : connexion MySQL non autorisée.');
        }
        foreach (['prospects','opportunites','activites_commerciales','devis','proformas','audit_log'] as $t) {
            if (!Schema::hasTable($t)) { throw new LogicException('Migration 013 manquante : '.$t); }
        }
        DB::beginTransaction(); $this->transactionOuverte = true;
        $this->societeA = (int)DB::table('societes')->insertGetId(['code'=>'T013A','nom'=>'Société test A','actif'=>1]);
        $this->societeB = (int)DB::table('societes')->insertGetId(['code'=>'T013B','nom'=>'Société test B','actif'=>1]);
        $uid = (int)DB::table('users')->insertGetId([
            'nom'=>'Direction 013','email'=>'direction013@example.test',
            'password_hash'=>password_hash('FortitudeTest013!2026', PASSWORD_ARGON2ID),
            'acces_groupe'=>'aucun','actif'=>1,
        ]);
        DB::table('user_societes')->insert(['user_id'=>$uid,'societe_id'=>$this->societeA,'role'=>'direction']);
        $this->direction = User::query()->findOrFail($uid);
    }
    protected function tearDown(): void
    {
        try { if ($this->transactionOuverte) { while (DB::transactionLevel()>0) { DB::rollBack(); } } }
        finally { $this->transactionOuverte=false; parent::tearDown(); }
    }
    private function connecter(): void
    {
        $this->actingAs($this->direction)->withSession(['societe_active_id'=>$this->societeA,
            'fortitude_mfa_user_id'=>$this->direction->id]);
    }
    private function prospect(int $societe, string $nom='Prospect test'): int
    {
        return (int)DB::table('prospects')->insertGetId(['societe_id'=>$societe,'nom'=>$nom,'statut'=>'nouveau']);
    }
    private function affaire(int $societe, int $prospect): int
    {
        return (int)DB::table('opportunites')->insertGetId(['societe_id'=>$societe,'prospect_id'=>$prospect,
            'titre'=>'Affaire test','etape'=>'qualification']);
    }
    private function formulaireProspect(string $nom='Prospect créé'): array { return ['nom'=>$nom,'statut'=>'nouveau']; }
    private function formulaireAffaire(array $extra=[]): array
    {
        return array_merge(['titre'=>'Installation','etape'=>'proposition','montant_estime_ht'=>'250000.50'], $extra);
    }
    public function test_tableau_commercial_accessible(): void
    {
        $this->connecter(); $this->get('/commercial')->assertOk()->assertSee('Proformas validées');
    }
    public function test_creer_prospect_avec_audit(): void
    {
        $this->connecter(); $this->post('/commercial/prospects',$this->formulaireProspect())->assertRedirect();
        self::assertSame(1, DB::table('prospects')->where('societe_id',$this->societeA)->count());
        self::assertSame(1, DB::table('audit_log')->where('table_name','prospects')->where('societe_id',$this->societeA)->count());
    }
    public function test_isolation_lecture_prospect_autre_societe(): void
    {
        $id=$this->prospect($this->societeB,'Information confidentielle'); $this->connecter();
        $this->get('/commercial/prospects/'.$id)->assertNotFound();
        $this->put('/commercial/prospects/'.$id,$this->formulaireProspect('Intrusion'))->assertNotFound();
    }
    public function test_lien_client_inter_societe_refuse(): void
    {
        $client=(int)DB::table('clients')->insertGetId(['societe_id'=>$this->societeB,'code'=>'T013SEC','nom'=>'Client B']);
        $this->connecter(); $this->post('/commercial/prospects',$this->formulaireProspect()+['client_id'=>$client])
            ->assertSessionHasErrors('client_id');
    }
    public function test_creer_opportunite_et_montant_decimal(): void
    {
        $prospect=$this->prospect($this->societeA); $this->connecter();
        $this->post('/commercial/prospects/'.$prospect.'/opportunites',$this->formulaireAffaire())->assertRedirect();
        self::assertSame('250000.50',(string)DB::table('opportunites')->where('societe_id',$this->societeA)->value('montant_estime_ht'));
    }
    public function test_opportunite_prospect_autre_societe_refusee(): void
    {
        $prospect=$this->prospect($this->societeB); $this->connecter();
        $this->post('/commercial/prospects/'.$prospect.'/opportunites',$this->formulaireAffaire())->assertNotFound();
    }
    public function test_lien_devis_autre_societe_refuse(): void
    {
        $prospect=$this->prospect($this->societeA); $opp=$this->affaire($this->societeA,$prospect);
        $devis=(int)DB::table('devis')->insertGetId(['societe_id'=>$this->societeB,
            'date_devis'=>'2026-10-01','nom'=>'Confidentiel','etat'=>'en_cours']);
        $this->connecter();
        $this->put('/commercial/opportunites/'.$opp,$this->formulaireAffaire(['devis_id'=>$devis]))->assertSessionHasErrors('devis_id');
    }
    public function test_lien_proforma_autre_societe_refuse(): void
    {
        $client=(int)DB::table('clients')->insertGetId(['societe_id'=>$this->societeB,'code'=>'T013PC','nom'=>'Client B']);
        $proforma=(int)DB::table('proformas')->insertGetId(['societe_id'=>$this->societeB,
            'date_validation'=>'2026-10-01','client_id'=>$client]);
        $prospect=$this->prospect($this->societeA); $opp=$this->affaire($this->societeA,$prospect);
        $this->connecter();
        $this->put('/commercial/opportunites/'.$opp,$this->formulaireAffaire(['proforma_id'=>$proforma]))->assertSessionHasErrors('proforma_id');
    }
    public function test_activite_entreprise_avec_audit(): void
    {
        $prospect=$this->prospect($this->societeA);$opp=$this->affaire($this->societeA,$prospect);
        $this->connecter();
        $this->post('/commercial/opportunites/'.$opp.'/activites',[
            'type'=>'relance','date_activite'=>'2026-10-30T10:00','compte_rendu'=>'Client à rappeler',
        ])->assertRedirect();
        self::assertSame(1, DB::table('activites_commerciales')->where('societe_id',$this->societeA)->count());
        self::assertSame(1, DB::table('audit_log')->where('table_name','activites_commerciales')->count());
    }
    public function test_lecture_groupe_ne_peut_pas_modifier(): void
    {
        $id=$this->prospect($this->societeA);
        DB::table('users')->where('id',$this->direction->id)->update(['acces_groupe'=>'lecture']);
        $this->direction->refresh(); $this->connecter();
        $this->get('/commercial/prospects/'.$id)->assertOk();
        $this->post('/commercial/prospects',$this->formulaireProspect())->assertForbidden();
        $this->put('/commercial/prospects/'.$id,$this->formulaireProspect())->assertForbidden();
    }
    public function test_changement_etape_ne_cree_pas_proforma(): void
    {
        $prospect=$this->prospect($this->societeA);$opp=$this->affaire($this->societeA,$prospect);
        $this->connecter();
        $this->put('/commercial/opportunites/'.$opp,$this->formulaireAffaire(['etape'=>'gagne']))->assertRedirect();
        self::assertSame('gagne',DB::table('opportunites')->where('id',$opp)->value('etape'));
        self::assertSame(0,DB::table('proformas')->where('societe_id',$this->societeA)->count());
    }
    public function test_les_devis_dautres_societes_ne_saffichent_pas(): void
    {
        DB::table('devis')->insert(['societe_id'=>$this->societeB,
            'date_devis'=>'2026-10-01','nom'=>'SECRET DEVIS 013','etat'=>'valide']);
        $this->connecter(); $this->get('/commercial')->assertOk()->assertDontSee('SECRET DEVIS 013');
    }
}
