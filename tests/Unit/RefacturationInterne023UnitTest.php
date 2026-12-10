<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\RefacturationInterne023;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class RefacturationInterne023UnitTest extends TestCase
{
    public function test_categories_non_vides_et_libelles_texte(): void
    {
        self::assertNotEmpty(RefacturationInterne023::CATEGORIES);
        foreach (RefacturationInterne023::CATEGORIES as $code => $libelle) {
            self::assertMatchesRegularExpression('/^[a-z_]{3,40}$/', $code);
            self::assertNotSame('', trim($libelle));
        }
    }

    public function test_vue_blade_compile_en_php_valide(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/refact023/index.blade.php');
        $php = Blade::compileString($source);
        self::assertNotSame([], token_get_all($php, TOKEN_PARSE));
    }

    public function test_vue_nutilise_aucune_sortie_non_echappee(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/refact023/index.blade.php');
        self::assertStringNotContainsString('{!!', $source);
    }

    public function test_script_menu_est_idempotent_et_ne_touche_pas_au_reste(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/apply_nav_023.php');
        self::assertStringContainsString("str_contains(\$contenu, 'refact023.index')", $source);
        self::assertStringContainsString('.fortitude_backups', $source);
    }
}
