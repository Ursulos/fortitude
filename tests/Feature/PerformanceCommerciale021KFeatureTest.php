<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Services\PerformanceCommerciale021K;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class PerformanceCommerciale021KFeatureTest extends TestCase
{
    private int $s;
    private int $commercial;
    private int $client;
    private int $proforma;
    private PerformanceCommerciale021K $service;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDatabaseName() !== 'fortitude_test') {
            throw new \LogicException('ARRÊT : la suite 021-K s’exécute uniquement sur fortitude_test.');
        }
        DB::beginTransaction();
        $societe=DB::table('societes')->orderBy('id')->value('id');
        if ($societe===null) {
            for ($n=210;$n<=254;$n++) {
                if (!DB::table('societes')->where('id',$n)->exists()) {
                    DB::table('societes')->insert(['id'=>$n,'code'=>'TEST21K','nom'=>'Société de test 021K','actif'=>1]);
                    $societe=$n;break;
                }
            }
        }
        if ($societe===null) { throw new \LogicException('Aucun ID de société disponible dans fortitude_test.'); }
        $this->s=(int)$societe;
        $key='K'.substr(bin2hex(random_bytes(5)),0,10);
        $this->commercial=(int)DB::table('commerciaux')->insertGetId([
            'societe_id'=>$this->s,'nom'=>'Commercial test '.$key,'actif'=>1,
        ]);
        $this->client=(int)DB::table('clients')->insertGetId([
            'societe_id'=>$this->s,'code'=>$key,'nom'=>'Client temporaire 021K',
        ]);
        $this->proforma=(int)DB::table('proformas')->insertGetId([
            'societe_id'=>$this->s,'date_validation'=>'2026-06-15','client_id'=>$this->client,
            'commercial_id'=>$this->commercial,'vente_ht'=>'100000.00',
            'location_ht'=>'0.00','ponctuels_ht'=>'0.00','dispositif_humain_ht'=>'0.00',
        ]);
        $this->service=new PerformanceCommerciale021K();
    }

    protected function tearDown(): void
    {
        if(DB::transactionLevel()>0) { DB::rollBack(); }
        parent::tearDown();
    }

    private function ligne(): object
    {
        foreach($this->service->lire($this->s,'2026-06','2026-06',null)['rows'] as $r) {
            if ($r->id===$this->commercial) { return $r; }
        }
        throw new \LogicException('Commercial de test non trouvé.');
    }

    public function test_proforma_et_contrat_ne_doublent_pas_la_production_ht(): void
    {
        DB::table('contrats_clients')->insert([
            'societe_id'=>$this->s,'client_id'=>$this->client,'proforma_id'=>$this->proforma,
            'reference'=>'KCT'.substr(bin2hex(random_bytes(5)),0,10),'objet'=>'Contrat test',
            'statut'=>'actif','date_debut'=>'2026-06-16','periodicite'=>'mensuel',
            'montant_ht_previsionnel'=>'100000.00','created_at'=>now(),'updated_at'=>now(),
        ]);
        $r=$this->ligne();
        self::assertSame('100000.00',$r->proformas_ht);
        self::assertSame(1,$r->proformas);
        self::assertSame(1,$r->contrats);
    }

    public function test_objectif_et_pourcentage_de_realisation(): void
    {
        $this->service->objectif($this->s,[
            'commercial_id'=>$this->commercial,'periode'=>'2026-06',
            'objectif_proformas_ht'=>'125000.00','objectif_contrats'=>2,'objectif_visites'=>4,
        ],null);
        $r=$this->ligne();
        self::assertSame('125000.00',$r->objectif_ht);
        self::assertSame(80.0,$r->taux_objectif);
        self::assertSame(4,$r->objectif_visites);
    }

    public function test_attribution_proforma_et_refus_de_transferer_une_proforma_v2(): void
    {
        $autre=(int)DB::table('proformas')->insertGetId([
            'societe_id'=>$this->s,'date_validation'=>'2026-06-18','client_id'=>$this->client,
            'commercial_id'=>null,'vente_ht'=>'50000.00',
        ]);
        $avant=$this->service->lire($this->s,'2026-06','2026-06',null);
        self::assertGreaterThanOrEqual(1,$avant['non_attribues']['proformas']);
        $this->service->affecter($this->s,'proforma',$autre,$this->commercial,null);
        self::assertSame('150000.00',$this->ligne()->proformas_ht);
        $commercial2=(int)DB::table('commerciaux')->insertGetId([
            'societe_id'=>$this->s,'nom'=>'Second test '.substr(bin2hex(random_bytes(5)),0,10),'actif'=>1,
        ]);
        $this->expectException(ValidationException::class);
        $this->service->affecter($this->s,'proforma',$this->proforma,$commercial2,null);
    }

    public function test_visite_attribuee_avec_prospect_et_opportunite(): void
    {
        $pr=(int)DB::table('prospects')->insertGetId([
            'societe_id'=>$this->s,'nom'=>'Prospect 021K','statut'=>'nouveau',
            'created_at'=>'2026-06-10 10:00:00','updated_at'=>'2026-06-10 10:00:00',
        ]);
        $op=(int)DB::table('opportunites')->insertGetId([
            'societe_id'=>$this->s,'prospect_id'=>$pr,'titre'=>'Projet 021K',
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $this->service->affecter($this->s,'prospect',$pr,$this->commercial,null);
        DB::table('activites_commerciales')->insert([
            'societe_id'=>$this->s,'opportunite_id'=>$op,'type'=>'visite',
            'date_activite'=>'2026-06-19 10:00:00','compte_rendu'=>'Visite test',
            'created_by'=>1,'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('contrats_clients')->insert([
            'societe_id'=>$this->s,'client_id'=>$this->client,'opportunite_id'=>$op,
            'reference'=>'KCONV'.substr(bin2hex(random_bytes(5)),0,10),'objet'=>'Conversion cohorte',
            'statut'=>'actif','date_debut'=>'2026-07-01','periodicite'=>'mensuel',
            'montant_ht_previsionnel'=>'25000.00','created_at'=>now(),'updated_at'=>now(),
        ]);
        $r=$this->ligne();
        self::assertSame(1,$r->prospects);
        self::assertSame(1,$r->visites);
        self::assertSame(1,$r->prospects_convertis);
        self::assertSame(100.0,$r->taux_conversion);
    }

    public function test_resiliation_confirmee_mesure_le_revenu_recurrent_expose(): void
    {
        $contrat=(int)DB::table('contrats_clients')->insertGetId([
            'societe_id'=>$this->s,'client_id'=>$this->client,'proforma_id'=>$this->proforma,
            'reference'=>'KRES'.substr(bin2hex(random_bytes(5)),0,10),'objet'=>'Contrat à résilier',
            'statut'=>'clos','date_debut'=>'2026-05-01','periodicite'=>'trimestriel',
            'montant_ht_previsionnel'=>'300000.00','created_at'=>now(),'updated_at'=>now(),
        ]);
        $legacy=(int)DB::table('resiliations')->insertGetId([
            'societe_id'=>$this->s,'date_resiliation'=>'2026-06-20',
            'client_id'=>$this->client,'nature'=>'resiliation',
        ]);
        DB::table('dossiers_resiliation_021j')->insert([
            'societe_id'=>$this->s,'resiliation_id'=>$legacy,'contrat_id'=>$contrat,
            'client_id'=>$this->client,'nature'=>'resiliation','statut'=>'validee',
            'date_effet'=>'2026-06-20','motif'=>'Demande test',
            'reference_demande'=>'KR'.substr(bin2hex(random_bytes(5)),0,10),
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        $r=$this->ligne();
        self::assertSame(1,$r->resiliations);
        self::assertSame('100000.00',$r->recurrent_perdu);
    }

    public function test_refuse_attribution_dun_document_hors_societe(): void
    {
        $autreSociete=DB::table('societes')->where('id','<>',$this->s)->value('id');
        if($autreSociete===null){
            for($n=200;$n<=254;$n++){
                if(!DB::table('societes')->where('id',$n)->exists()){
                    DB::table('societes')->insert(['id'=>$n,'code'=>'KSO'.$n,'nom'=>'Autre société de test','actif'=>1]);
                    $autreSociete=$n;break;
                }
            }
        }
        if($autreSociete===null){$this->markTestSkipped('Aucun deuxième identifiant de société dans la base de test.');}
        $commercial2=(int)DB::table('commerciaux')->insertGetId([
            'societe_id'=>$autreSociete,'nom'=>'Autre commercial '.substr(bin2hex(random_bytes(5)),0,10),'actif'=>1,
        ]);
        $this->expectException(ValidationException::class);
        $this->service->affecter((int)$autreSociete,'proforma',$this->proforma,$commercial2,null);
    }

    public function test_vue_blade_compile_en_php_valide(): void
    {
        $blade=(string)file_get_contents(resource_path('views/commercial021k/index.blade.php'));
        $php=Blade::compileString($blade);
        try { eval('if(false){ ?>'.$php.'<?php }'); }
        catch (\ParseError $e) { self::fail('La vue Blade ne compile pas : '.$e->getMessage()); }
        self::assertNotSame('',$php);
    }
}
