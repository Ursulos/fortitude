<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\StockMateriel021I;
use PHPUnit\Framework\TestCase;

final class StockMateriel021ITest extends TestCase
{
    private function source(string $path): string
    {
        return (string)file_get_contents(dirname(__DIR__,2).'/'.$path);
    }

    public function test_types_de_mouvements_v2_conserves(): void
    {
        self::assertCount(8,StockMateriel021I::LIBELLES);
        self::assertContains('sortie_installation',StockMateriel021I::SORTIES);
        self::assertContains('entree_retour_resiliation',StockMateriel021I::ENTREES);
    }

    public function test_migration_additive_et_sans_destruction_historique(): void
    {
        $s=$this->source('database/migrations/2026_11_01_021900_etendre_mouvements_stock_021i.php');
        self::assertStringContainsString("Schema::table('mouvements_stock'",$s);
        self::assertStringContainsString('site_client_id_021i',$s);
        self::assertStringContainsString('resiliation_id_021i',$s);
        self::assertStringNotContainsString('Schema::create(\'mouvements_stock\'',$s);
        self::assertStringContainsString('uq_021i_operation',$s);
    }

    public function test_ecriture_stock_et_client_sous_verrou_transactionnel(): void
    {
        $s=$this->source('app/Services/StockMateriel021I.php');
        self::assertStringContainsString('DB::transaction',$s);
        self::assertStringContainsString('lockForUpdate',$s);
        self::assertStringContainsString('Stock insuffisant',$s);
        self::assertStringContainsString('quantité supérieure',$s);
        self::assertStringContainsString('serie',$s);
        self::assertStringNotContainsString('->delete()',$s);
    }

    public function test_droits_et_societe_active(): void
    {
        $controller=$this->source('app/Http/Controllers/StockMateriel021IController.php');
        $acces=$this->source('app/Support/AccesStock021I.php');
        self::assertStringContainsString('SocieteActive::id',$controller);
        self::assertStringContainsString('AccesStock021I::ecrire',$controller);
        self::assertStringContainsString("$".'user->acces_groupe === \'lecture\'',$acces);
    }

    public function test_routes_mfa_et_throttle(): void
    {
        $s=$this->source('routes/web.php');
        self::assertStringContainsString('ROUTES-STOCK-021I',$s);
        self::assertStringContainsString('VerifierMfaFortitude::class',$s);
        self::assertStringContainsString("->name('stock021i.mouvement')",$s);
        self::assertStringContainsString("->name('stock021i.client')",$s);
        self::assertStringContainsString('throttle:15,1',$s);
    }

    public function test_vue_stock_avec_parc_client_et_deroulants(): void
    {
        $s=$this->source('resources/views/stock021i/index.blade.php');
        self::assertStringContainsString('Matériel installé chez les clients',$s);
        self::assertStringContainsString('Retour après résiliation',$this->source('app/Services/StockMateriel021I.php'));
        self::assertStringContainsString('<details',$s);
        self::assertSame(1,substr_count($s,'@section('));
        self::assertSame(1,substr_count($s,'@endsection'));
    }
}
