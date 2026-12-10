<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class Interface020FTest extends TestCase
{
    private static function lire(string $chemin): string
    {
        $file = dirname(__DIR__, 2).'/'.$chemin;
        self::assertFileExists($file);
        return (string) file_get_contents($file);
    }

    public function test_ancien_degrade_rouge_nest_plus_charge(): void
    {
        $vue = self::lire('resources/views/layouts/app.blade.php');
        self::assertStringNotContainsString('fortitude020e.css', $vue);
        self::assertSame(1, substr_count($vue, 'fortitude020f.css?v=1'));
        self::assertGreaterThan(strpos($vue, 'fortitude020d.css?v=1'), strpos($vue, 'fortitude020f.css?v=1'));
    }

    public function test_fond_en_tete_est_exactement_le_degrade_sidebar_019b(): void
    {
        $sidebar = self::lire('public/css/fortitude019b.css');
        $top = self::lire('public/css/fortitude020f.css');
        $degrade = 'linear-gradient(175deg,#141c2b 0%,var(--brand-ink) 96%)';
        self::assertStringContainsString('background:'.$degrade, $sidebar);
        self::assertStringContainsString('background: '.$degrade, $top);
    }

    public function test_sidebar_pas_modifiee_par_la_nouvelle_feuille(): void
    {
        $css = self::lire('public/css/fortitude020f.css');
        self::assertStringNotContainsString('.sidebar {', $css);
        self::assertStringNotContainsString('background-attachment: fixed', $css);
        self::assertStringNotContainsString('--chrome-gradient', $css);
    }

    public function test_sans_rouge_vif_force_ni_nouveau_fond_icone(): void
    {
        $css = self::lire('public/css/fortitude020f.css');
        self::assertStringNotContainsString('#FF0000', $css);
        self::assertStringNotContainsString('radial-gradient(', $css);
        self::assertStringNotContainsString('societe-chip-019b {', $css);
    }

    public function test_deux_logos_et_palette_active_preserves(): void
    {
        $vue = self::lire('resources/views/layouts/app.blade.php');
        self::assertSame(2, substr_count($vue, '<img '));
        self::assertStringContainsString("'ink'", $vue);
        self::assertStringContainsString('route(\'societe.changer\')', $vue);
    }

    public function test_impression_blanc_preserve(): void
    {
        $css = self::lire('public/css/fortitude020f.css');
        self::assertStringContainsString('@media print', $css);
        self::assertStringContainsString('background: #fff !important', $css);
    }
}
