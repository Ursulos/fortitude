<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Resiliation021J;
use App\Services\StockMateriel021I;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class Resiliation021JFeatureTest extends TestCase
{
    private int $s;
    private int $client;
    private int $site;
    private int $contrat;
    private int $article;
    private int $seq = 0;
    private Resiliation021J $resiliation;
    private StockMateriel021I $stock;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDatabaseName() !== 'fortitude_test') {
            throw new \LogicException('ARRÊT : tests 021-J exclusivement sur fortitude_test.');
        }
        DB::beginTransaction();
        $soc = DB::table('societes')->orderBy('id')->value('id');
        if ($soc === null) {
            for ($n=220; $n<=254; $n++) {
                if (!DB::table('societes')->where('id',$n)->exists()) {
                    DB::table('societes')->insert(['id'=>$n,'code'=>'RJ21J','nom'=>'Société test résiliation','actif'=>1]);
                    $soc=$n;
                    break;
                }
            }
            if ($soc === null) { throw new \LogicException('Aucun identifiant de société test disponible.'); }
        }
        $this->s=(int)$soc;
        $this->client=(int)DB::table('clients')->insertGetId([
            'societe_id'=>$this->s,'code'=>'RJ21-C','nom'=>'Client temporaire 021J',
        ]);
        $this->site=(int)DB::table('sites_clients')->insertGetId([
            'societe_id'=>$this->s,'client_id'=>$this->client,'code'=>'RJ21-S','nom'=>'Site temporaire 021J',
        ]);
        $this->contrat=(int)DB::table('contrats_clients')->insertGetId([
            'societe_id'=>$this->s,'client_id'=>$this->client,'site_client_id'=>$this->site,
            'reference'=>'RJ21-CONTRAT','objet'=>'Télésurveillance','statut'=>'actif',
            'date_debut'=>'2026-01-01','periodicite'=>'mensuel','montant_ht_previsionnel'=>'120000.00',
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('echeances_contrat')->insert([
            'societe_id'=>$this->s,'contrat_id'=>$this->contrat,'numero_periode'=>1,
            'date_debut_periode'=>'2026-10-01','date_fin_periode'=>'2026-10-31',
            'date_prevue'=>'2026-10-01','montant_ht_previsionnel'=>'120000.00',
        ]);
        $this->article=(int)DB::table('articles')->insertGetId([
            'societe_id'=>$this->s,'reference'=>'RJ21-MAT','designation'=>'Matériel test retour',
            'actif'=>1,'suivi_serie_021i'=>0,
        ]);
        $this->resiliation=new Resiliation021J();
        $this->stock=new StockMateriel021I();
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel()>0) { DB::rollBack(); }
        parent::tearDown();
    }

    private function mouvement(string $type,string $quantite,?int $client=null,?int $site=null,?int $resiliation=null): int
    {
        $this->seq++;
        return $this->stock->mouvement($this->s,[
            'article_id'=>$this->article,'date_mouvement'=>'2026-09-01',
            'type'=>$type,'quantite'=>$quantite,'client_id'=>$client,'site_client_id_021i'=>$site,
            'resiliation_id_021i'=>$resiliation,'reference_document'=>'BON-'.$this->seq,
            'operation_uuid_021i'=>sprintf('10000000-0000-4000-8000-%012d',$this->seq),
        ],null);
    }

    private function demande(string $nature='resiliation',string $effet='2026-10-01'): int
    {
        $this->seq++;
        return $this->resiliation->creer($this->s,[
            'contrat_id'=>$this->contrat,'nature'=>$nature,'date_effet'=>$effet,
            'reference_demande'=>'RJ21-D-'.$this->seq,'motif'=>'Demande du client',
        ],null);
    }

    public function test_validation_bloque_previsions_et_fixe_le_materiel_a_restituer(): void
    {
        $this->mouvement('entree_achat','5');
        $this->mouvement('sortie_installation','3',$this->client,$this->site);
        $id=$this->demande();
        self::assertSame('actif',DB::table('contrats_clients')->where('id',$this->contrat)->value('statut'));
        $this->resiliation->valider($this->s,$id,null);
        self::assertSame('clos',DB::table('contrats_clients')->where('id',$this->contrat)->value('statut'));
        self::assertEquals(1,DB::table('echeances_contrat')->where('contrat_id',$this->contrat)->value('bloquee_021j'));
        $d=$this->resiliation->dossier($this->s,$id);
        self::assertSame('3.00',$this->resiliation->lignes($this->s,$d)['reste']);
        self::assertEquals(2,(float)$this->stock->inventaire($this->s)->firstWhere('id',$this->article)->disponible);
    }

    public function test_restitution_partielle_puis_totale_et_cloture(): void
    {
        $this->mouvement('entree_achat','4');
        $this->mouvement('sortie_installation','3',$this->client,$this->site);
        $id=$this->demande();
        $this->resiliation->valider($this->s,$id,null);
        $d=$this->resiliation->dossier($this->s,$id);
        $ligne=$this->resiliation->lignes($this->s,$d)['lignes'][0];
        $this->retour($id,(int)$ligne->id,'2');
        self::assertSame('1.00',$this->resiliation->lignes($this->s,$d)['reste']);
        try { $this->resiliation->cloturer($this->s,$id,null); self::fail('La clôture aurait dû être refusée.'); }
        catch (ValidationException $e) { self::assertNotEmpty($e->errors()); }
        $this->retour($id,(int)$ligne->id,'1');
        self::assertSame('0.00',$this->resiliation->lignes($this->s,$d)['reste']);
        $this->resiliation->cloturer($this->s,$id,null);
        self::assertSame('cloturee',$this->resiliation->dossier($this->s,$id)->statut);
        self::assertEquals(4,(float)$this->stock->inventaire($this->s)->firstWhere('id',$this->article)->disponible);
    }

    private function retour(int $id,int $ligne,string $q): void
    {
        $this->seq++;
        $this->resiliation->restituer($this->s,$id,$ligne,[
            'date_mouvement'=>'2026-10-02','quantite'=>$q,
            'reference_document'=>'PV-RETOUR-'.$this->seq,
            'operation_uuid_021i'=>sprintf('20000000-0000-4000-8000-%012d',$this->seq),
        ],null,$this->stock);
    }

    public function test_refus_de_retour_en_exces_et_retour_apres_cloture(): void
    {
        $this->mouvement('entree_achat','1');
        $this->mouvement('sortie_installation','1',$this->client,$this->site);
        $id=$this->demande();
        $this->resiliation->valider($this->s,$id,null);
        $d=$this->resiliation->dossier($this->s,$id);
        $ligne=$this->resiliation->lignes($this->s,$d)['lignes'][0];
        try { $this->retour($id,(int)$ligne->id,'2'); self::fail('Retour excessif accepté.'); }
        catch (ValidationException $e) { self::assertNotEmpty($e->errors()); }
        $this->retour($id,(int)$ligne->id,'1');
        $this->resiliation->cloturer($this->s,$id,null);
        $this->expectException(ValidationException::class);
        $this->retour($id,(int)$ligne->id,'1');
    }

    public function test_demande_future_ne_coupe_pas_un_contrat_actif(): void
    {
        $id=$this->demande('resiliation','2099-01-01');
        $this->expectException(ValidationException::class);
        try { $this->resiliation->valider($this->s,$id,null); }
        finally { self::assertSame('actif',DB::table('contrats_clients')->where('id',$this->contrat)->value('statut')); }
    }

    public function test_suspension_ne_fait_pas_rentrer_le_materiel_au_depot(): void
    {
        $this->mouvement('entree_achat','1');
        $this->mouvement('sortie_installation','1',$this->client,$this->site);
        $id=$this->demande('suspension');
        $this->resiliation->valider($this->s,$id,null);
        self::assertSame('suspendu',DB::table('contrats_clients')->where('id',$this->contrat)->value('statut'));
        self::assertSame('0.00',$this->resiliation->lignes($this->s,$this->resiliation->dossier($this->s,$id))['reste']);
        self::assertEquals(0,(float)$this->stock->inventaire($this->s)->firstWhere('id',$this->article)->disponible);
    }

    public function test_vues_blade_compilees_sans_erreur_php(): void
    {
        foreach(['index','show'] as $vue) {
            $s=(string)file_get_contents(resource_path('views/resiliations021j/'.$vue.'.blade.php'));
            $php=Blade::compileString($s);
            try { eval('if(false){ ?>'.$php.'<?php }'); }
            catch(\ParseError $e) { self::fail('Compilation Blade '.$vue.': '.$e->getMessage()); }
            self::assertNotSame('',$php);
        }
    }
}
