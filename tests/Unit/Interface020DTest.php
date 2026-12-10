<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Interface020DTest extends TestCase
{
    private static function lire(string $chemin): string
    {
        $source = dirname(__DIR__, 2).'/'.$chemin;
        self::assertFileExists($source);
        return (string) file_get_contents($source);
    }

    public function test_deux_et_uniquement_deux_logos_de_societe_sur_le_layout(): void
    {
        $vue = self::lire('resources/views/layouts/app.blade.php');
        self::assertSame(2, substr_count($vue, '<img '));
        self::assertSame(2, substr_count($vue, "<img src=\"{{ asset(\$theme019b['logo']) }}\""));
    }

    public function test_sidebar_et_selecteur_retirent_les_logos_superflus(): void
    {
        $vue = self::lire('resources/views/layouts/app.blade.php');
        self::assertStringContainsString('class="societe-emblem-019b logo-tile-019c"', $vue);
        self::assertStringContainsString('class="select-logo-019c"', $vue);
        self::assertStringNotContainsString('class="top-logo-019c"', $vue);
        self::assertStringNotContainsString("asset('brands/019c/holding.svg')", $vue);
        self::assertStringContainsString('FORTITUDE<small>PARTNERS LTD</small>', $vue);
    }

    public function test_aucun_logo_repetitif_dans_le_hero_du_tableau_de_bord(): void
    {
        $vue = self::lire('resources/views/dashboard.blade.php');
        self::assertStringNotContainsString('overview-hero-mark-019d', $vue);
        self::assertStringNotContainsString("asset(\$themeAccueil019d['logo'])", $vue);
        self::assertStringContainsString("@can('viewAny', \$raccourci['modele'])", $vue);
        self::assertStringContainsString('Montant::afficher', $vue);
    }

    public function test_style_020d_charge_apres_les_styles_020(): void
    {
        $vue = self::lire('resources/views/layouts/app.blade.php');
        self::assertStringContainsString('fortitude-020d', $vue);
        self::assertStringContainsString('fortitude020d.css?v=1', $vue);
        self::assertLessThan(strpos($vue, 'fortitude020d.css?v=1'), strpos($vue, 'fortitude020.css?v=1'));
    }

    public function test_topbar_est_sombre_et_les_boutons_sont_accessibles(): void
    {
        $css = self::lire('public/css/fortitude020d.css');
        self::assertStringContainsString('background:var(--top-bg)', $css);
        self::assertStringContainsString('color:var(--top-text)', $css);
        self::assertStringContainsString(':focus-visible', $css);
        self::assertStringContainsString('@media(max-width:700px)', $css);
    }

    public static function marques(): array
    {
        return [
            'Holding' => ['holding'], 'Nexora' => ['nexora'],
            'Argos' => ['argos'], 'Aegis' => ['aegis'],
            'Sentinel' => ['sentinel'], 'Asteria' => ['asteria'],
            'Aurion' => ['aurion'],
        ];
    }

    #[DataProvider('marques')]
    public function test_palette_sombre_dediee_a_la_societe(string $cle): void
    {
        $css = self::lire('public/css/fortitude020d.css');
        self::assertStringContainsString('.fortitude-020d.theme-'.$cle, $css);
    }

    public function test_autorisations_et_changement_de_societe_inchanges(): void
    {
        $vue = self::lire('resources/views/layouts/app.blade.php');
        self::assertStringContainsString('SocieteActive::id(auth()->user())', $vue);
        self::assertStringContainsString("route('societe.changer')", $vue);
        self::assertStringContainsString('@csrf', $vue);
        self::assertStringContainsString("@include('layouts.navigation019')", $vue);
    }
}
