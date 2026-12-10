<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ThemeSociete019B;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ThemeSociete019BTest extends TestCase
{
    public static function societes(): array
    {
        return [
            'nexora' => ['Nexora Solutions', 'nexora'],
            'argos' => ['Argos Vision 24', 'argos'],
            'aegis' => ['Aegis Alarm 24', 'aegis'],
            'sentinel' => ['Sentinel Response', 'sentinel'],
            'asteria' => ['Asteria Services', 'asteria'],
            'aurion' => ['Aurion', 'aurion'],
            'inconnue' => ['Autre société locale', 'holding'],
        ];
    }

    #[DataProvider('societes')]
    public function test_palette_reconnue_par_nom(string $nom, string $attendu): void
    {
        $theme = ThemeSociete019B::pour((object) ['code' => 'TEST', 'nom' => $nom]);
        self::assertSame($attendu, $theme['key']);
        self::assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $theme['accent']);
        self::assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $theme['soft']);
    }

    public function test_palette_est_controllee_et_independante_des_champs_inconnus(): void
    {
        $theme = ThemeSociete019B::pour((object) [
            'code' => 'TEST', 'nom' => 'Aegis Alarm 24',
            'couleur' => 'red; background:url(https://bad.example)',
        ]);
        self::assertSame('#BF2C45', $theme['accent']);
    }

    public function test_palette_par_code_meme_si_nom_modifie(): void
    {
        $theme = ThemeSociete019B::pour((object) ['code' => 'ARGOS', 'nom' => 'Société renommée']);
        self::assertSame('argos', $theme['key']);
    }
}
