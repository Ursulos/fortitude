<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Services\StockMateriel021I;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class StockMateriel021IFeatureTest extends TestCase
{
    private int $s;
    private int $client;
    private int $site;
    private int $article;
    private StockMateriel021I $service;
    private int $seq=0;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDatabaseName()!=='fortitude_test') {
            throw new \LogicException('ARRÊT : les tests 021-I utilisent exclusivement fortitude_test.');
        }
        DB::beginTransaction();
        $soc=DB::table('societes')->orderBy('id')->value('id');
        if ($soc===null) {
            // Identifiant explicite sans solliciter AUTO_INCREMENT TINYINT déjà saturé.
            $id=null;
            for($n=220;$n<=254;$n++) {
                if(!DB::table('societes')->where('id',$n)->exists()) { $id=$n; break; }
            }
            if ($id===null) { throw new \LogicException('Pas de société disponible pour la fixture 021-I.'); }
            DB::table('societes')->insert(['id'=>$id,'code'=>'STOCK21I','nom'=>'Société de test stock','actif'=>1]);
            $soc=$id;
        }
        $this->s=(int)$soc;
        $this->client=(int)DB::table('clients')->insertGetId(['societe_id'=>$this->s,'code'=>'ST21-CLIENT','nom'=>'Client test matériel']);
        $this->site=(int)DB::table('sites_clients')->insertGetId([
            'societe_id'=>$this->s,'client_id'=>$this->client,'code'=>'ST21-SITE','nom'=>'Site client pilote',
        ]);
        $this->article=(int)DB::table('articles')->insertGetId([
            'societe_id'=>$this->s,'reference'=>'ST21-CAMERA','designation'=>'Caméra de test',
            'seuil_alerte'=>1,'actif'=>1,'suivi_serie_021i'=>0,
        ]);
        $this->service=new StockMateriel021I();
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel()>0) { DB::rollBack(); }
        parent::tearDown();
    }

    private function mouvement(string $type,string $q,?int $client=null,?int $site=null,?string $serie=null,?int $resiliation=null): int
    {
        ++$this->seq;
        return $this->service->mouvement($this->s,[
            'article_id'=>$this->article,'type'=>$type,'date_mouvement'=>'2026-08-01',
            'quantite'=>$q,'client_id'=>$client,'site_client_id_021i'=>$site,
            'resiliation_id_021i'=>$resiliation,'numero_serie'=>$serie,
            'reference_document'=>'DOCUMENT-'.$this->seq,
            'operation_uuid_021i'=>sprintf('00000000-0000-4000-8000-%012d',$this->seq),
        ],null);
    }

    public function test_achat_installation_et_retour_met_a_jour_depot_et_parc_client(): void
    {
        $this->mouvement('entree_achat','5');
        $this->mouvement('sortie_installation','3',$this->client,$this->site);
        self::assertSame('2.00',(string)$this->service->inventaire($this->s)->firstWhere('id',$this->article)->disponible);
        self::assertEquals(3,(float)$this->service->materielClients($this->s,$this->client)->first()->installe);
        $this->mouvement('entree_retour_resiliation','2',$this->client,$this->site);
        self::assertSame('4.00',(string)$this->service->inventaire($this->s)->firstWhere('id',$this->article)->disponible);
        self::assertEquals(1,(float)$this->service->materielClients($this->s,$this->client)->first()->installe);
    }

    public function test_sortie_superieure_au_stock_interdite(): void
    {
        $this->mouvement('entree_achat','1');
        $this->expectException(ValidationException::class);
        $this->mouvement('sortie_installation','2',$this->client,$this->site);
    }

    public function test_retour_superieur_au_parc_interdit(): void
    {
        $this->mouvement('entree_achat','2');
        $this->mouvement('sortie_installation','1',$this->client,$this->site);
        $this->expectException(ValidationException::class);
        $this->mouvement('entree_retour_resiliation','2',$this->client,$this->site);
    }

    public function test_numero_serie_installe_revient_et_peut_etre_reinstalle(): void
    {
        DB::table('articles')->where('id',$this->article)->update(['suivi_serie_021i'=>1]);
        $this->mouvement('entree_achat','1',null,null,'CAM-021I-0001');
        $this->mouvement('sortie_installation','1',$this->client,$this->site,'CAM-021I-0001');
        self::assertCount(1,$this->service->seriesInstallees($this->s,$this->client));
        $this->mouvement('entree_retour_resiliation','1',$this->client,$this->site,'CAM-021I-0001');
        self::assertCount(0,$this->service->seriesInstallees($this->s,$this->client));
        $this->mouvement('sortie_installation','1',$this->client,$this->site,'CAM-021I-0001');
        self::assertCount(1,$this->service->seriesInstallees($this->s,$this->client));
    }

    public function test_site_appartient_obligatoirement_au_client(): void
    {
        $autre=(int)DB::table('clients')->insertGetId(['societe_id'=>$this->s,'code'=>'ST21-AUTRE','nom'=>'Autre client']);
        $this->mouvement('entree_achat','1');
        $this->expectException(ValidationException::class);
        $this->mouvement('sortie_installation','1',$autre,$this->site);
    }

    public function test_resiliation_d_un_autre_client_ne_peut_pas_justifier_un_retour(): void
    {
        $autre=(int)DB::table('clients')->insertGetId(['societe_id'=>$this->s,'code'=>'ST21-RES-AUTRE','nom'=>'Autre client résilié']);
        $resiliation=(int)DB::table('resiliations')->insertGetId([
            'societe_id'=>$this->s,'client_id'=>$autre,'date_resiliation'=>'2026-07-01','nature'=>'resiliation',
        ]);
        $this->mouvement('entree_achat','2');
        $this->mouvement('sortie_installation','1',$this->client,$this->site);
        $this->expectException(ValidationException::class);
        $this->mouvement('entree_retour_resiliation','1',$this->client,$this->site,null,$resiliation);
    }

    public function test_une_serie_deja_installee_ne_peut_pas_etre_rachetee(): void
    {
        DB::table('articles')->where('id',$this->article)->update(['suivi_serie_021i'=>1]);
        $this->mouvement('entree_achat','1',null,null,'CAM-021I-0002');
        $this->mouvement('sortie_installation','1',$this->client,$this->site,'CAM-021I-0002');
        $this->expectException(ValidationException::class);
        $this->mouvement('entree_achat','1',null,null,'CAM-021I-0002');
    }

    public function test_rapport_blade_se_compile(): void
    {
        foreach(['index','client'] as $vue) {
            $contenu=(string)file_get_contents(resource_path('views/stock021i/'.$vue.'.blade.php'));
            $compile=Blade::compileString($contenu);
            try { eval('if(false){ ?>'.$compile.'<?php }'); }
            catch(\ParseError $e) { self::fail('Blade '.$vue.' : '.$e->getMessage()); }
            self::assertNotSame('',$compile);
        }
    }
}
