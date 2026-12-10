<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\AccueilMetier019D;
use App\Support\ThemeSociete019B;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DesignAccueil019DTest extends TestCase
{
    public static function societes(): array
    {
        return [
            'holding' => ['Fortitude Partners', 'holding'],
            'nexora' => ['Nexora Solutions', 'nexora'],
            'argos' => ['Argos Vision 24', 'argos'],
            'aegis' => ['Aegis Alarm 24', 'aegis'],
            'sentinel' => ['Sentinel Response', 'sentinel'],
            'asteria' => ['Asteria Services', 'asteria'],
            'aurion' => ['Aurion', 'aurion'],
        ];
    }

    #[DataProvider('societes')]
    public function test_identite_et_raccourcis_de_la_societe(string $nom, string $cle): void
    {
        $theme = ThemeSociete019B::pour((object) ['nom' => $nom, 'code' => 'TEST']);
        self::assertSame($cle, $theme['key']);
        self::assertFileExists(dirname(__DIR__, 2).'/public/'.$theme['logo']);

        $profil = AccueilMetier019D::pour($cle);
        self::assertNotSame('', $profil['titre']);
        self::assertNotSame('', $profil['description']);
        self::assertNotEmpty($profil['raccourcis']);
        foreach ($profil['raccourcis'] as $raccourci) {
            self::assertNotSame('', $raccourci['label']);
            self::assertMatchesRegularExpression('/^[a-zA-Z0-9._-]+$/', $raccourci['route']);
            self::assertStringStartsWith('App\\Models\\', $raccourci['modele']);
            self::assertNotSame('', $raccourci['icone']);
        }
    }

    public function test_theme_inconnu_utilise_un_accueil_de_repli(): void
    {
        self::assertSame(AccueilMetier019D::pour('holding'), AccueilMetier019D::pour('non-repertorie'));
    }

    public function test_les_vues_conservent_permissions_et_montants_v2(): void
    {
        $racine = dirname(__DIR__, 2);
        $vue = (string) file_get_contents($racine.'/resources/views/dashboard.blade.php');
        self::assertStringContainsString("@can('viewAny', \$raccourci['modele'])", $vue);
        self::assertStringContainsString('Montant::afficher', $vue);
        self::assertStringContainsString('Hors rejets', $vue);
        self::assertStringContainsString('Hors reprises de solde', $vue);
        self::assertStringContainsString('Accès limité', $vue);
    }

    public function test_feuille_de_style_chargement_et_palette_locale(): void
    {
        $racine = dirname(__DIR__, 2);
        $layout = (string) file_get_contents($racine.'/resources/views/layouts/app.blade.php');
        $style = (string) file_get_contents($racine.'/public/css/fortitude019d.css');
        self::assertStringContainsString('fortitude019d.css', $layout);
        self::assertStringContainsString('fortitude-019d', $layout);
        self::assertStringContainsString('.theme-aurion', $style);
        self::assertStringContainsString('.theme-aegis', $style);
        self::assertStringContainsString('var(--brand-accent)', $style);
        self::assertFileExists($racine.'/public/brands/019d/relief.svg');
    }
}
