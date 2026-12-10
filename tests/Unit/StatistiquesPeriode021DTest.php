<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\StatistiquesPeriode021D;
use PHPUnit\Framework\TestCase;

final class StatistiquesPeriode021DTest extends TestCase
{
    public function test_comparaison_dates_inclusives_sur_deux_annees(): void
    {
        self::assertSame(['du'=>'2025-12-28','au'=>'2025-12-31','jours'=>4],
            StatistiquesPeriode021D::periodePrecedente('2026-01-01','2026-01-04'));
    }

    public function test_refuse_periods_invalides(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StatistiquesPeriode021D::periodePrecedente('2026-02-30','2026-03-02');
    }

    public function test_refuse_periode_inverse(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StatistiquesPeriode021D::periodePrecedente('2026-05-08','2026-05-01');
    }

    public function test_variation_sans_division_par_zero(): void
    {
        self::assertNull(StatistiquesPeriode021D::variation('100.00','0.00'));
        self::assertSame(25.0, StatistiquesPeriode021D::variation('125.00','100.00'));
        self::assertSame(-50.0, StatistiquesPeriode021D::variation('50.00','100.00'));
    }

    public function test_delta_avec_arithmetique_decimale_exacte(): void
    {
        self::assertSame('0.10',StatistiquesPeriode021D::delta('0.30','0.20'));
        self::assertSame('-900.00',StatistiquesPeriode021D::delta('100.00','1000.00'));
    }

    public function test_presenter_conserve_toutes_les_semaines_et_leur_cumul(): void
    {
        $r=['encaisse'=>['total'=>'150.00'],'facture'=>['total'=>'300.00'],'avoir'=>['total'=>'20.00'],
            'semaines'=>[
                ['cle'=>'202601','encaisse'=>'100.00','cumul_encaisse'=>'100.00'],
                ['cle'=>'202602','encaisse'=>'50.00','cumul_encaisse'=>'150.00']]];
        $vue=StatistiquesPeriode021D::presenter($r,['encaisse'=>'200.00','facture'=>'0','avoir'=>'0'],
            ['du'=>'2025-12-18','au'=>'2025-12-31','jours'=>14],
            [['cle'=>'2026-01','encaisse'=>'150.00','facture'=>'300.00','avoir'=>'20.00']], []);
        self::assertCount(2,$vue['semaines']);
        self::assertSame('150.00',$vue['semaines'][1]['cumul_encaisse']);
        self::assertSame(-50.0,$vue['semaines'][1]['evolution_encaisse']);
        self::assertSame('-50.00',$vue['comparaison']['encaisse']['ecart']);
        self::assertSame(50.0,$vue['mois'][0]['largeur_encaisse']);
        self::assertSame(100.0,$vue['mois'][0]['largeur_facture']);
        self::assertSame('0.00',$vue['controles021d']['ecart_mensuel_encaisse']);
        self::assertSame('150.00',$vue['controles021d']['ecart_delais_encaisse']);
    }

    public function test_requetes_limitees_a_la_societe_et_aux_periodes(): void
    {
        $s=file_get_contents(__DIR__.'/../../app/Services/StatistiquesPeriode021D.php');
        self::assertGreaterThanOrEqual(4,substr_count($s,"->where('societe_id', $".'societe)'));
        self::assertStringContainsString("->where('e.societe_id',$".'societe)', $s);
        self::assertStringContainsString("->on('f.societe_id','=','e.societe_id')",$s);
        self::assertStringContainsString("->where('e.statut','<>','rejete')",$s);
        self::assertStringContainsString("->where('f.origine','=','facture')",$s);
    }

    public function test_page_preserve_stats_et_controles_historique(): void
    {
        $v=file_get_contents(__DIR__.'/../../resources/views/statistiques/periode.blade.php');
        foreach (['statuts','modes','comptes','controle','cumul_encaisse','evolution_encaisse','delais'] as $f) {
            self::assertStringContainsString($f,$v);
        }
        self::assertGreaterThanOrEqual(5,substr_count($v,'<details'));
    }

    public function test_controller_conserve_request_et_societe_active(): void
    {
        $c=file_get_contents(__DIR__.'/../../app/Http/Controllers/StatistiquesPeriodeController.php');
        self::assertStringContainsString('ConsulterStatistiquesPeriodeRequest',$c);
        self::assertStringContainsString('SocieteActive::id($request->user())',$c);
        self::assertStringContainsString('$service->calculer($societeId',$c);
        self::assertStringContainsString('$complement->analyser($societeId',$c);
    }

    public function test_classement_et_reprises_sage_ne_sont_pas_confondus(): void
    {
        $s=file_get_contents(__DIR__.'/../../app/Services/StatistiquesPeriode021D.php');
        self::assertStringContainsString("->where('origine','facture')",$s);
        self::assertStringContainsString('sans_facture',$s);
        self::assertStringContainsString('avant_facture',$s);
        self::assertStringContainsString('DATEDIFF(e.date_encaissement,f.date_facture)',$s);
    }
}
