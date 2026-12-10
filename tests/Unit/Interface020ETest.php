<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class Interface020ETest extends TestCase
{
    private static function lire(string $path): string
    {
        $file = dirname(__DIR__, 2).'/'.$path;
        self::assertFileExists($file);
        return (string) file_get_contents($file);
    }

    public function test_style_020e_est_charge_apres_020d(): void
    {
        $html = self::lire('resources/views/layouts/app.blade.php');
        self::assertStringContainsString('fortitude020e.css?v=1', $html);
        self::assertGreaterThan(strpos($html, 'fortitude020d.css?v=1'), strpos($html, 'fortitude020e.css?v=1'));
    }

    public function test_sidebar_et_entete_partagent_meme_degrade(): void
    {
        $css = self::lire('public/css/fortitude020e.css');
        self::assertStringContainsString('.fortitude-020d .sidebar,', $css);
        self::assertStringContainsString('.fortitude-020d .top {', $css);
        self::assertStringContainsString('background-image: var(--chrome-gradient)', $css);
        self::assertStringContainsString('background-attachment: fixed', $css);
        self::assertStringContainsString('background-size: 100vw 100vh', $css);
    }

    public function test_rouge_pur_et_nuit_angle_superieur_droit(): void
    {
        $css = self::lire('public/css/fortitude020e.css');
        self::assertStringContainsString('--chrome-edge: #FF0000', $css);
        self::assertStringContainsString('--chrome-navy: #141c2b', $css);
        self::assertStringContainsString('at 100% 0%', $css);
        self::assertStringContainsString('at 0% 0%', $css);
        self::assertStringContainsString('at 0% 100%', $css);
        self::assertStringContainsString('at 100% 100%', $css);
    }

    public function test_les_autres_themes_suivent_leur_couleur_sans_changement_de_droits(): void
    {
        $css = self::lire('public/css/fortitude020e.css');
        $vue = self::lire('resources/views/layouts/app.blade.php');
        self::assertStringContainsString('--chrome-edge: var(--brand-accent)', $css);
        self::assertStringContainsString("SocieteActive::id(auth()->user())", $vue);
        self::assertStringContainsString("route('societe.changer')", $vue);
        self::assertStringContainsString('@csrf', $vue);
    }

    public function test_deux_logos_et_aucune_modification_du_dashboard(): void
    {
        $vue = self::lire('resources/views/layouts/app.blade.php');
        self::assertSame(2, substr_count($vue, '<img '));
        self::assertStringNotContainsString('class="top-logo-019c"', $vue);
        $dash = self::lire('resources/views/dashboard.blade.php');
        self::assertStringNotContainsString('overview-hero-mark-019d', $dash);
    }

    public function test_impression_conserve_fond_blanc(): void
    {
        $css = self::lire('public/css/fortitude020e.css');
        self::assertStringContainsString('@media print', $css);
        self::assertStringContainsString('background-image: none !important', $css);
    }
}
