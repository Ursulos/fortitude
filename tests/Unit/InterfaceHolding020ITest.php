<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class InterfaceHolding020ITest extends TestCase
{
    private static function vue(): string
    {
        $path = dirname(__DIR__, 2).'/resources/views/holding/index.blade.php';
        self::assertFileExists($path);
        return (string) file_get_contents($path);
    }

    public function test_indicateurs_prioritaires_et_filtre_restent_visibles(): void
    {
        $vue = self::vue();
        $partieVisible = explode('<details ', $vue, 2)[0];
        self::assertStringContainsString('finance-filters', $partieVisible);
        self::assertStringContainsString('holding-totals', $partieVisible);
        self::assertStringContainsString("$".'rapport[\'total\'][\'annuel\']', $partieVisible);
        self::assertSame(4, substr_count($partieVisible, '<article'));
    }

    public function test_sections_trop_longues_sont_initialement_repliees(): void
    {
        $vue = self::vue();
        self::assertSame(5, substr_count($vue, '<details '));
        self::assertSame(5, substr_count($vue, '</details>'));
        self::assertSame(5, substr_count($vue, '<summary '));
        self::assertStringNotContainsString('<details open', $vue);
        self::assertStringNotContainsString('<details class="ft-accordion-020h holding-accordion-020i" open', $vue);
        self::assertStringContainsString('ft-accordion-body-020h', $vue);
    }

    public function test_toutes_les_rubriques_holding_restent_accessibles(): void
    {
        $vue = self::vue();
        foreach ([
            'Synthèse par société', 'Balance âgée', 'Trésorerie et fournisseurs',
            'Suivi des opérations', 'Stock et résiliations',
            'Évolution mensuelle comparée', 'Méthodologie et limites',
        ] as $rubrique) {
            self::assertStringContainsString($rubrique, $vue);
        }
        self::assertSame(2, substr_count($vue, '<table>'));
        self::assertSame(4, substr_count($vue, 'holding-panel'));
    }

    public function test_les_calculs_financiers_restent_dans_la_vue(): void
    {
        $vue = self::vue();
        foreach ([
            "'facture_ttc'", "'facture_net'", "'encaissé'",
            "'encaisse'", "'total_du'", "'fournisseurs_restant'",
            "'ca_signe_ht'", "'controle_du'",
        ] as $champ) {
            if ($champ === "'encaissé'") {
                self::assertStringContainsString('Encaissé', $vue);
                continue;
            }
            self::assertStringContainsString($champ, $vue);
        }
        self::assertStringContainsString("$"."rapport['mensuel']", $vue);
        self::assertStringContainsString('reprises Sage', $vue);
    }

    public function test_styles_020h_reutilises_sans_modifier_le_layout(): void
    {
        $vue = self::vue();
        self::assertSame(5, substr_count($vue, 'ft-accordion-summary-020h'));
        self::assertStringNotContainsString('<script', $vue);
        $layout = dirname(__DIR__, 2).'/resources/views/layouts/app.blade.php';
        self::assertFileExists($layout);
        self::assertStringContainsString('fortitude020h.css', (string) file_get_contents($layout));
    }
}
