<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ReglesResiliation021J;
use PHPUnit\Framework\TestCase;

final class Resiliation021JUnitTest extends TestCase
{
    private function source(string $f): string { return (string)file_get_contents(dirname(__DIR__,2).'/'.$f); }

    public function test_transitions_protegees(): void
    {
        self::assertTrue(ReglesResiliation021J::transition('demande','valider'));
        self::assertTrue(ReglesResiliation021J::transition('demande','annuler'));
        self::assertTrue(ReglesResiliation021J::transition('validee','cloturer'));
        self::assertFalse(ReglesResiliation021J::transition('demande','cloturer'));
        self::assertFalse(ReglesResiliation021J::transition('cloturee','annuler'));
        self::assertFalse(ReglesResiliation021J::transition('annulee','valider'));
    }

    public function test_cle_distingue_les_sites_et_series(): void
    {
        self::assertNotSame(ReglesResiliation021J::cleMateriel(1,null,null),ReglesResiliation021J::cleMateriel(1,2,null));
        self::assertNotSame(ReglesResiliation021J::cleMateriel(1,2,'A'),ReglesResiliation021J::cleMateriel(1,2,'B'));
    }

    public function test_migration_additive_et_documents_conserves(): void
    {
        $src=$this->source('database/migrations/2026_11_01_022000_create_dossiers_resiliation_021j.php');
        self::assertStringContainsString("Schema::create('dossiers_resiliation_021j'",$src);
        self::assertStringContainsString("Schema::create('materiel_resiliation_021j'",$src);
        self::assertStringContainsString("Schema::table('echeances_contrat'",$src);
        self::assertStringContainsString('bloquee_021j',$src);
        self::assertStringNotContainsString("Schema::drop('resiliations'",$src);
    }

    public function test_stock_source_unique_et_retour_sous_verrou(): void
    {
        $s=$this->source('app/Services/StockMateriel021I.php');
        self::assertStringContainsString("DB::table('mouvements_stock')",$s);
        self::assertStringContainsString("$".'suivi021j->statut', $s);
        self::assertStringContainsString("DB::table('materiel_resiliation_021j')",$s);
        self::assertStringContainsString('lockForUpdate',$s);
        self::assertStringContainsString('quantité restant à restituer',$s);
    }

    public function test_finances_non_modifiees_par_resiliation(): void
    {
        $s=$this->source('app/Services/Resiliation021J.php');
        self::assertStringContainsString('controle_financier_effectue',$s);
        self::assertStringNotContainsString("DB::table('factures')->delete",$s);
        self::assertStringNotContainsString("DB::table('encaissements')->delete",$s);
        self::assertStringNotContainsString("DB::table('avoirs')->delete",$s);
    }

    public function test_routes_et_protection_droits(): void
    {
        $r=$this->source('routes/web.php');
        $a=$this->source('app/Support/AccesResiliation021J.php');
        self::assertStringContainsString('ROUTES-RESILIATIONS-021J',$r);
        self::assertStringContainsString('VerifierMfaFortitude::class',$r);
        self::assertStringContainsString("->name('resiliations021j.cloturer')",$r);
        self::assertStringContainsString("->name('resiliations021j.restituer')",$r);
        self::assertStringContainsString("$".'user->acces_groupe === \'lecture\'',$a);
        self::assertStringContainsString("'direction'",$a);
    }

    public function test_deux_vues_repliables_et_sans_rubans(): void
    {
        foreach(['index','show'] as $v) {
            $s=$this->source('resources/views/resiliations021j/'.$v.'.blade.php');
            self::assertSame(1,substr_count($s,'@section('));
            self::assertSame(1,substr_count($s,'@endsection'));
            self::assertStringContainsString('<details',$s);
            self::assertStringNotContainsString('border-left:5px',$s);
        }
    }
}
