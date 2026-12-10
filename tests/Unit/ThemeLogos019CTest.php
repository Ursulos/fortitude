<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ThemeSociete019B;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ThemeLogos019CTest extends TestCase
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
    public function test_logo_issu_d_une_liste_blanche_et_existant(string $nom, string $key): void
    {
        $theme = ThemeSociete019B::pour((object) ['nom' => $nom, 'code' => 'TEST']);
        self::assertSame($key, $theme['key']);
        self::assertSame('brands/019c/'.$key.'.svg', $theme['logo']);
        $chemin = dirname(__DIR__, 2).'/public/'.$theme['logo'];
        self::assertFileExists($chemin);
        $source = (string) file_get_contents($chemin);
        self::assertStringContainsString('<svg', $source);
        self::assertStringContainsString('data:image/png;base64,', $source);
    }

    public function test_nom_inconnu_retombe_sur_identite_groupe(): void
    {
        $theme = ThemeSociete019B::pour((object) ['nom' => 'Societe sans marque', 'code' => 'X']);
        self::assertSame('brands/019c/holding.svg', $theme['logo']);
    }

    public function test_un_champ_logo_controle_par_le_navigateur_est_ignore(): void
    {
        $theme = ThemeSociete019B::pour((object) [
            'nom' => 'Aegis Alarm 24', 'code' => 'AEGIS', 'logo' => '../secret.svg',
        ]);
        self::assertSame('brands/019c/aegis.svg', $theme['logo']);
    }
}
