# Fortitude — Livraison 020J-A : correction du test des graphiques décisionnels

**Constat :** le test 020-J contient `"->where('societe_id', $id)"` : PHP interprète `$id` dans cette chaîne à guillemets doubles, ce qui produit un avertissement « Undefined variable $id » et fait chercher `->where('societe_id', )` au lieu du texte littéral.

**Correction :** échapper uniquement le `$` du texte recherché (`\$id`). Les deux requêtes de `Graphiques020J.php` filtrent bien la société active, et le code applicatif n'est pas modifié.

**Périmètre :** remplace **uniquement** `tests/Unit/GraphiquesDecisionnels020JTest.php`. Aucun changement des graphiques, règles d'accès, calculs financiers, CSS, vues, schéma ou base MySQL.

**Prérequis :** livraison 020-J installée. Sauvegardes automatiques gérées par `apply_patch.php`.

### FILE: tests/Unit/GraphiquesDecisionnels020JTest.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class GraphiquesDecisionnels020JTest extends TestCase
{
    private static function contenu(string $path): string
    {
        $file = dirname(__DIR__, 2).'/'.$path;
        self::assertFileExists($file);
        return (string) file_get_contents($file);
    }

    public function test_layout_charge_les_assets_locaux_sans_cdn(): void
    {
        $layout=self::contenu('resources/views/layouts/app.blade.php');
        self::assertStringContainsString('/css/fortitude020j.css', $layout);
        self::assertStringContainsString('/js/fortitude020j.js', $layout);
        self::assertStringNotContainsString('cdn.jsdelivr', $layout);
    }

    public function test_tableau_de_bord_protege_les_graphiques_financiers(): void
    {
        $vue=self::contenu('resources/views/dashboard.blade.php');
        $pos=strpos($vue, 'Graphiques020J::mensuelSociete');
        self::assertNotFalse($pos);
        $avant=substr($vue, max(0,$pos-500),500);
        self::assertStringContainsString('@if($indicateurs !== null)', $avant);
        self::assertStringContainsString('ft-chart-table-toggle-020j', $vue);
        self::assertStringContainsString('Montant::afficher', $vue);
    }

    public function test_requetes_filtrees_par_societe_et_droits(): void
    {
        $source=self::contenu('app/Support/Graphiques020J.php');
        self::assertStringContainsString('AccesComptable::voir($user)', $source);
        self::assertStringContainsString('SocieteActive::id($user)', $source);
        // \$id est un texte recherché dans le code source, pas une variable du test.
        self::assertSame(2, substr_count($source,"->where('societe_id', \$id)"));
        self::assertStringContainsString("->where('origine', 'facture')",$source);
        self::assertStringContainsString("->where('statut', '<>', 'rejete')",$source);
        self::assertSame(2,substr_count($source,"->groupByRaw('YEAR("));
    }

    public function test_vue_holding_reutilise_les_resultats_du_service(): void
    {
        $vue=self::contenu('resources/views/holding/index.blade.php');
        self::assertStringContainsString("$"."rapport['mensuel']",$vue);
        self::assertStringContainsString("$"."rapport['societes']",$vue);
        self::assertStringContainsString('retardsHolding020j',$vue);
        self::assertSame(3,substr_count($vue,'data-ft-chart-title='));
        self::assertSame(5,substr_count($vue,'holding-accordion-020i')); // Les cinq panneaux 020-I sont conservés.
        self::assertStringContainsString('Évolution mensuelle comparée', $vue);
    }

    public function test_graphiques_secondaires_replies_par_defaut(): void
    {
        $vue=self::contenu('resources/views/holding/index.blade.php');
        self::assertSame(2,substr_count($vue,'<details class="ft-accordion-020h ft-chart-fold-020j">'));
        self::assertStringNotContainsString('<details open', $vue);
        self::assertSame(2,substr_count($vue,'<table>'));
    }

    public function test_svg_sans_dependance_externe_et_chargement_progressif(): void
    {
        $js=self::contenu('public/js/fortitude020j.js');
        self::assertStringContainsString("closest('details:not([open])')",$js);
        self::assertStringContainsString("addEventListener('toggle'",$js);
        self::assertStringContainsString("createElementNS",$js);
        self::assertStringNotContainsString('fetch(', $js);
        self::assertStringNotContainsString('innerHTML', $js);
    }

    public function test_les_styles_ne_retouchent_pas_la_navigation(): void
    {
        $css=self::contenu('public/css/fortitude020j.css');
        self::assertStringContainsString('.ft-chart-card-020j', $css);
        self::assertStringNotContainsString('.sidebar', $css);
        self::assertStringNotContainsString('.top {', $css);
    }
}
```
