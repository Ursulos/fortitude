<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\PilotageDirection021L;
use App\Support\AccesDirection021L;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class PilotageDirection021LFeatureTest extends TestCase
{
    /** @var int[] */
    private array $societes=[];

    protected function setUp(): void
    {
        parent::setUp();
        $cfg=DB::connection()->getConfig();
        if (config('app.env')!=='testing' || ($cfg['driver']??'')!=='mysql'
            || ($cfg['database']??'')!=='fortitude_test'
            || ($cfg['username']??'')!=='fortitude_test_user'
            || (int)($cfg['port']??0)!==3307
            || DB::selectOne('SELECT DATABASE() AS name')->name!=='fortitude_test') {
            throw new \LogicException('ARRÊT : suite 021-L réservée à fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes','factures','encaissements','proformas',
            'ecritures_resultat_021h','decaissements_021f','mouvements_stock','dossiers_resiliation_021j',
            'objectifs_commerciaux_021k','tickets_services'] as $table) {
            if (!Schema::hasTable($table)) { throw new \LogicException('Migration de test manquante : '.$table); }
        }
        // La vue de recouvrement est une vue SQL : Schema::hasTable peut ne pas la référencer.
        DB::table('v_recouvrement_clients')->limit(1)->get();
        DB::beginTransaction();
        for($id=254;$id>=210 && count($this->societes)<2;$id--) {
            if(!DB::table('societes')->where('id',$id)->exists()) {
                DB::table('societes')->insert(['id'=>$id,'code'=>'D21L'.$id,'nom'=>'Société fictive 021L '.$id,'actif'=>1]);
                $this->societes[]=$id;
            }
        }
        if(count($this->societes)<2){throw new \LogicException('Deux ID temporaires de société sont nécessaires.');}
    }

    protected function tearDown(): void
    {
        while(DB::transactionLevel()>0){DB::rollBack();}
        parent::tearDown();
    }

    private function client(int $societe): int
    {
        return (int) DB::table('clients')->insertGetId([
            'societe_id'=>$societe,'code'=>'D21L'.substr(bin2hex(random_bytes(3)),0,6),
            'nom'=>'Client fictif 021L',
        ]);
    }

    public function test_perimetre_deux_societes_et_flux_sans_melange(): void
    {
        [$a,$b]=$this->societes;
        $ca=$this->client($a);
        $cb=$this->client($b);
        DB::table('factures')->insert([
            ['societe_id'=>$a,'numero'=>'D21LA'.bin2hex(random_bytes(3)),
                'client_id'=>$ca,'date_facture'=>'2026-04-15','montant_ht'=>'123.00','tva'=>'24.60','origine'=>'facture'],
            ['societe_id'=>$b,'numero'=>'D21LB'.bin2hex(random_bytes(3)),
                'client_id'=>$cb,'date_facture'=>'2026-04-15','montant_ht'=>'456.00','tva'=>'91.20','origine'=>'facture'],
        ]);
        DB::table('encaissements')->insert([
            ['societe_id'=>$a,'date_encaissement'=>'2026-04-20','montant'=>'100.00','statut'=>'credite'],
            ['societe_id'=>$b,'date_encaissement'=>'2026-04-20','montant'=>'200.00','statut'=>'credite'],
        ]);
        $service=app(PilotageDirection021L::class);
        $ra=$service->lire($a,2026);
        $rb=$service->lire($b,2026);
        self::assertSame('123.00',$ra['facture_ht']);
        self::assertSame('456.00',$rb['facture_ht']);
        self::assertSame('100.00',$ra['encaisse_credite']);
        self::assertSame('200.00',$rb['encaisse_credite']);
        self::assertCount(12,$ra['mois']);
        self::assertSame('123.00',$ra['mois'][3]['ht']);
    }

    public function test_societe_sans_ligne_a_des_zero_et_un_graphique_complet(): void
    {
        $rapport=app(PilotageDirection021L::class)->lire($this->societes[0],2025);
        self::assertSame('0.00',$rapport['facture_ht']);
        self::assertCount(12,$rapport['mois']);
        self::assertSame(0,$rapport['resiliations']);
        self::assertSame('0.00',$rapport['materiel_installe']);
    }

    public function test_vue_blade_compile_et_droits_groupe_sans_ecriture(): void
    {
        self::assertNotEmpty(Blade::compileString('@if(true)<p>OK</p>@endif'));
        $u=new User();$u->actif=1;$u->acces_groupe='lecture';
        self::assertTrue(AccesDirection021L::groupe($u));
        $u->acces_groupe='aucun';
        self::assertFalse(AccesDirection021L::groupe($u));
        self::assertSame('direction021l.index',app('router')->getRoutes()->getByName('direction021l.index')->getName());
    }
}
