<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\IndicateursCommerciaux021K as I;
use PHPUnit\Framework\TestCase;

final class PerformanceCommerciale021KUnitTest extends TestCase
{
    private function lire(string $chemin): string { return (string)file_get_contents(dirname(__DIR__,2).'/'.$chemin); }

    public function test_calculs_ht_precis_et_arrondi(): void
    {
        self::assertSame('100000.01',I::somme('99999.99','0.02'));
        self::assertSame('33.33',I::equivalenceMensuelle('100.00','trimestriel'));
        self::assertSame('120.00',I::equivalenceMensuelle('120.00','mensuel'));
        self::assertSame('10.00',I::equivalenceMensuelle('120.00','annuel'));
    }

    public function test_taux_sans_objectif_ne_se_presente_pas_comme_zero(): void
    {
        self::assertNull(I::pourcentage('5','0'));
        self::assertSame(80.0,I::pourcentage('800','1000'));
        self::assertSame(125.0,I::pourcentage('1250','1000'));
    }

    public function test_periodes_inclusives_et_24_mois(): void
    {
        self::assertSame(['2026-01-01','2026-03-31'],I::dates('2026-01','2026-03'));
        self::assertSame(['2025-01-01','2026-12-31'],I::dates('2025-01','2026-12'));
        $this->expectException(\InvalidArgumentException::class);
        I::dates('2024-01','2026-12');
    }

    public function test_isolation_de_la_societe_et_source_attribuee(): void
    {
        $s=$this->lire('app/Services/PerformanceCommerciale021K.php');
        self::assertStringContainsString("->where('societe_id',\$societe)",$s);
        self::assertStringContainsString("->where('p.societe_id',\$societe)",$s);
        self::assertStringContainsString("->where('ct.societe_id',\$societe)",$s);
        self::assertStringContainsString("->where('r.societe_id',\$societe)",$s);
        self::assertStringContainsString('verifierCommercial',$s);
    }

    public function test_comptage_sans_double_comptabilisation_du_contrat(): void
    {
        $s=$this->lire('app/Services/PerformanceCommerciale021K.php');
        self::assertStringContainsString('p.vente_ht+p.location_ht+p.ponctuels_ht+p.dispositif_humain_ht',$s);
        self::assertStringNotContainsString('SUM(ct.montant_ht_previsionnel)',$s);
        self::assertStringContainsString('contratVendeur',$s);
    }

    public function test_resiliations_uniquement_validees(): void
    {
        $s=$this->lire('app/Services/PerformanceCommerciale021K.php');
        self::assertStringContainsString("->where('r.nature','resiliation')",$s);
        self::assertStringContainsString("->whereIn('r.statut',['validee','cloturee'])",$s);
        self::assertStringContainsString("->whereBetween('r.date_effet'",$s);
    }

    public function test_permissions_ecriture_direction_seulement(): void
    {
        $s=$this->lire('app/Support/AccesPerformance021K.php');
        self::assertStringContainsString("$".'user->acces_groupe === \'lecture\'',$s);
        self::assertStringContainsString("->where('role','direction')",$s);
        self::assertStringContainsString('AccesCommercial::voir',$s);
    }

    public function test_migration_additive_et_unicite(): void
    {
        $s=$this->lire('database/migrations/2026_11_01_022100_create_pilotage_commercial_021k.php');
        self::assertStringContainsString("Schema::create('objectifs_commerciaux_021k'",$s);
        self::assertStringContainsString("Schema::create('affectations_commerciales_021k'",$s);
        self::assertStringContainsString("Schema::create('journal_performance_021k'",$s);
        self::assertStringContainsString('uq_021k_objectif',$s);
        self::assertStringContainsString('uq_021k_attribution_source',$s);
        self::assertStringNotContainsString("Schema::table('proformas'",$s);
    }

    public function test_graphique_mensuel_supporte_les_periodes_sans_proforma(): void
    {
        $vue = $this->lire('resources/views/commercial021k/index.blade.php');
        self::assertStringContainsString('max(array_merge([1.0], array_map(', $vue);
        self::assertStringNotContainsString('max(1, ...array_map(', $vue);

        $maximum = static function (array $mois): float {
            return max(array_merge([1.0], array_map(
                static fn(array $item): float => (float) $item['montant'], $mois
            )));
        };

        self::assertSame(1.0, $maximum([]));
        self::assertSame(1.0, $maximum([['montant' => '0.00']]));
        self::assertSame(12500.0, $maximum([['montant' => '12500.00']]));
        self::assertSame(25000.0, $maximum([
            ['montant' => '12500.00'], ['montant' => '25000.00'], ['montant' => '0.00'],
        ]));
    }

    public function test_vues_sans_rubans_ni_obligation_javascript(): void
    {
        $v=$this->lire('resources/views/commercial021k/index.blade.php');
        $css=$this->lire('public/css/fortitude021k.css');
        self::assertSame(1,substr_count($v,'@section('));
        self::assertSame(1,substr_count($v,'@endsection'));
        self::assertStringContainsString('<details',$v);
        self::assertStringNotContainsString('border-left:5px',$css);
        self::assertStringContainsString('maxMois',$v);
    }
}
