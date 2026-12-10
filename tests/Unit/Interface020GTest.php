<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class Interface020GTest extends TestCase
{
    private static function fichier(string $path): string
    {
        $fichier = dirname(__DIR__, 2).'/'.$path;
        self::assertFileExists($fichier);
        return (string) file_get_contents($fichier);
    }

    public function test_nouveau_style_charge_apres_020d_sans_recharger_020f_020e(): void
    {
        $vue = self::fichier('resources/views/layouts/app.blade.php');
        self::assertSame(1, substr_count($vue, 'fortitude020g.css?v=1'));
        self::assertStringNotContainsString('fortitude020f.css', $vue);
        self::assertStringNotContainsString('fortitude020e.css', $vue);
        self::assertGreaterThan(strpos($vue, 'fortitude020d.css?v=1'), strpos($vue, 'fortitude020g.css?v=1'));
    }

    public function test_en_tete_degrade_horizontale_commence_par_le_bleu_de_la_sidebar(): void
    {
        $sidebar = self::fichier('public/css/fortitude019b.css');
        $css = self::fichier('public/css/fortitude020g.css');
        self::assertStringContainsString('linear-gradient(175deg,#141c2b 0%,var(--brand-ink) 96%)', $sidebar);
        self::assertStringContainsString('linear-gradient(90deg, #141c2b 0%, var(--topbar-middle) 48%, var(--topbar-end) 100%)', $css);
    }

    public function test_aegis_termine_en_rouge_sombre(): void
    {
        $css = self::fichier('public/css/fortitude020g.css');
        self::assertStringContainsString('.fortitude-020d.theme-aegis', $css);
        self::assertStringContainsString('--topbar-end:#741b2c', $css);
        self::assertStringNotContainsString('#ff0000', strtolower($css));
    }

    public function test_six_autres_themes_preserves(): void
    {
        $css = self::fichier('public/css/fortitude020g.css');
        foreach (['nexora','argos','sentinel','asteria','aurion','holding'] as $societe) {
            self::assertStringContainsString('.fortitude-020d.theme-'.$societe, $css);
        }
    }

    public function test_jonction_sans_liseres_ni_ombres(): void
    {
        $css = self::fichier('public/css/fortitude020g.css');
        foreach (['border-right: 0;', 'border-top: 0;', 'border-left: 0;', 'border-bottom: 0;', 'box-shadow: none;'] as $regle) {
            self::assertStringContainsString($regle, $css);
        }
        self::assertStringNotContainsString('background-attachment: fixed', $css);
    }

    public function test_deux_logos_et_societe_active_toujours_preserves(): void
    {
        $vue = self::fichier('resources/views/layouts/app.blade.php');
        self::assertSame(2, substr_count($vue, '<img '));
        self::assertStringContainsString("$"."theme019b['logo']", $vue);
        self::assertStringContainsString("route('societe.changer')", $vue);
    }

    public function test_version_mobile_et_impression(): void
    {
        $css = self::fichier('public/css/fortitude020g.css');
        self::assertStringContainsString('@media (max-width: 700px)', $css);
        self::assertStringContainsString('@media print', $css);
        self::assertStringContainsString('background: #fff !important;', $css);
    }
}
