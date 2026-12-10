<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\IndicateursDirection021L as I;
use PHPUnit\Framework\TestCase;

final class PilotageDirection021LUnitTest extends TestCase
{
    private function fichier(string $p): string
    {
        return (string)file_get_contents(dirname(__DIR__,2).'/'.$p);
    }

    public function test_calcul_exact_pour_le_stock_et_les_totaux(): void
    {
        self::assertSame('123456789012.35',I::ajouter('123456789012.34','0.01'));
        self::assertSame('22.50',I::produit('1.50','15.00'));
        self::assertSame('0.00',I::somme([], 'ht'));
    }

    public function test_variation_non_definie_lorsque_annee_precedente_est_nulle(): void
    {
        self::assertNull(I::variation('9000.00','0.00'));
        self::assertSame(25.0,I::variation('125.00','100.00'));
        self::assertSame(-50.0,I::variation('50.00','100.00'));
    }

    public function test_graphique_vide_et_zero_sont_sans_erreur_max(): void
    {
        self::assertSame(1.0,I::maximum([]));
        self::assertSame(1.0,I::maximum([['ht'=>'0.00']]));
        self::assertSame(125.0,I::maximum([['ht'=>'125.00'],['ht'=>'0.00']]));
    }

    public function test_somme_holding_par_societe_sans_changer_les_unites(): void
    {
        $base=[
            'facture_ht'=>'100.00','encaisse_credite'=>'80.00','decaisse_ttc'=>'20.00',
            'impaye_echu'=>'5.00','total_du'=>'9.00','resultat_provisoire'=>'30.00',
            'production_validee_ht'=>'70.00','recurrent_expose_mensuel'=>'6.00',
            'stock_valeur_indicative'=>'12.00','materiel_installe'=>'2.00',
            'resiliations'=>2,'dossiers_restitution'=>1,'articles_alerte'=>1,'tickets_ouverts'=>2,
            'proformas_non_attribuees'=>1,
        ];
        $res=I::consolidation([$base,$base]);
        self::assertSame('200.00',$res['facture_ht']);
        self::assertSame('160.00',$res['encaisse_credite']);
        self::assertSame('4.00',$res['materiel_installe']);
        self::assertSame(4,$res['resiliations']);
        self::assertSame(2,$res['dossiers_restitution']);
        self::assertSame('0.00',I::consolidation([])['facture_ht']);
    }

    public function test_acces_et_routes_n_autorisent_aucune_mutation(): void
    {
        $routes=$this->fichier('routes/web.php');
        self::assertStringContainsString("Route::get('/direction/pilotage'",$routes);
        self::assertStringContainsString("Route::get('/direction/groupe'",$routes);
        self::assertStringNotContainsString("Route::post('/direction/",$routes);
        $access=$this->fichier('app/Support/AccesDirection021L.php');
        self::assertStringContainsString("->where('role','direction')",$access);
        self::assertStringContainsString("['lecture','complet']",$access);
        $controller=$this->fichier('app/Http/Controllers/PilotageDirection021LController.php');
        self::assertStringContainsString('Acces::groupe',$controller);
        self::assertStringContainsString('Acces::societe',$controller);
    }

    public function test_ecrans_explicitent_les_distinctions_financieres_et_les_retours(): void
    {
        $vue=$this->fichier('resources/views/direction021l/index.blade.php');
        $groupe=$this->fichier('resources/views/direction021l/groupe.blade.php');
        self::assertStringContainsString('provisoire',$vue);
        self::assertStringContainsString('un retour physique',$vue);
        self::assertStringContainsString('non consolidée comptablement',$groupe);
        self::assertStringContainsString('<details',$vue);
        self::assertStringContainsString('<details',$groupe);
    }
}
