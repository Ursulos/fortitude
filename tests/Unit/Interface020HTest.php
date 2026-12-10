<?php
declare(strict_types=1);
namespace Tests\Unit;
use PHPUnit\Framework\TestCase;
final class Interface020HTest extends TestCase
{
    private static function fichier(string $path): string
    {
        $p = dirname(__DIR__, 2).'/'.$path;
        self::assertFileExists($p);
        return (string) file_get_contents($p);
    }
    public function test_styles_charges_apres_tous_les_themes(): void
    {
        $v=self::fichier('resources/views/layouts/app.blade.php');
        self::assertSame(1, substr_count($v,'fortitude020h.css?v=1'));
        self::assertGreaterThan(strpos($v,'fortitude020g.css?v=1'),strpos($v,'fortitude020h.css?v=1'));
        self::assertSame(1, substr_count($v,'fortitude020h.js?v=1'));
    }
    public function test_deux_logos_et_gradient_020g_intacts(): void
    {
        $v=self::fichier('resources/views/layouts/app.blade.php');
        self::assertSame(2, substr_count($v,'<img '));
        $g=self::fichier('public/css/fortitude020g.css');
        self::assertStringContainsString('#741b2c',$g);
        self::assertStringNotContainsString('.top {',$v);
    }
    public function test_suppression_du_ruban_de_hero(): void
    {
        $css=self::fichier('public/css/fortitude020h.css');
        self::assertStringContainsString('.overview-hero-019d', $css);
        self::assertStringContainsString('border-left: 1px solid var(--work-border);',$css);
        self::assertStringContainsString('background-image: none;',$css);
    }
    public function test_kpis_financiers_et_anciens_rubans_normalises(): void
    {
        $css=self::fichier('public/css/fortitude020h.css');
        foreach (['.metrics article','.finance-totals article','.total-primary','.holding-coverage','.kpi-card-019d'] as $cls) {
            self::assertStringContainsString($cls,$css);
        }
    }
    public function test_separation_etats_metier_preserves(): void
    {
        $css=self::fichier('public/css/fortitude020h.css');
        self::assertStringContainsString('contrôles et focus', $css);
        self::assertStringNotContainsString('.status {',$css);
        self::assertStringNotContainsString('.sidebar [aria-current',$css);
    }
    public function test_dashboard_garde_les_indicateurs_et_replie_secondaires(): void
    {
        $v=self::fichier('resources/views/dashboard.blade.php');
        self::assertStringContainsString('dashboard-kpis-019d',$v);
        self::assertStringContainsString('workspace-links-019d',$v);
        self::assertSame(3,substr_count($v,'<details '));
        self::assertStringContainsString('Suivi financier',$v);
        self::assertStringContainsString('Recouvrement',$v);
        self::assertStringNotContainsString('details open',$v);
    }
    public function test_import_ne_masque_pas_formulaire_et_replie_aide_historique(): void
    {
        $v=self::fichier('resources/views/imports020/index.blade.php');
        self::assertStringContainsString("route('imports020.charger')",$v);
        self::assertSame(3,substr_count($v,'<details '));
        self::assertStringContainsString('Procédure contrôlée',$v);
        self::assertStringContainsString('Derniers imports confirmés',$v);
        self::assertStringContainsString('Consultation seule',$v);
    }
    public function test_clients_filtre_reste_ouvert_si_recherche_active(): void
    {
        $v=self::fichier('resources/views/clients/index.blade.php');
        self::assertStringContainsString("trim((string) $".'recherche)', $v);
        self::assertStringContainsString('Filtres actifs',$v);
        self::assertStringContainsString("route('clients.index')",$v);
    }
    public function test_agences_formulaire_reouvre_sur_erreurs(): void
    {
        $v=self::fichier('resources/views/agences019/index.blade.php');
        self::assertStringContainsString('@if($errors->any()) open @endif',$v);
        self::assertStringContainsString("route('agences019.store')",$v);
    }
    public function test_table_lecture_seule_peut_afficher_toutes_les_lignes(): void
    {
        $js=self::fichier('public/js/fortitude020h.js');
        self::assertStringContainsString('MAX_ROWS = 10',$js);
        self::assertStringContainsString('aria-expanded',$js);
        self::assertStringContainsString("body.querySelector('form, input, select, textarea, button')",$js);
        self::assertStringContainsString('row.hidden = !expanded',$js);
    }
    public function test_sans_js_accordions_restent_natifs(): void
    {
        $css=self::fichier('public/css/fortitude020h.css');
        self::assertStringContainsString('.ft-accordion-summary-020h',$css);
        self::assertStringContainsString(':focus-visible',$css);
        self::assertStringContainsString('@media print',$css);
    }
}
