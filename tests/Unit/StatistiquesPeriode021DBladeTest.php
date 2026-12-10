<?php
declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\TestCase;

final class StatistiquesPeriode021DBladeTest extends TestCase
{
    private static function source(): string
    {
        $source = file_get_contents(__DIR__.'/../../resources/views/statistiques/periode.blade.php');
        self::assertNotFalse($source);
        return $source;
    }

    public function test_blade_ne_melange_pas_php_inline_et_blocs_php(): void
    {
        $source = self::source();
        self::assertDoesNotMatchRegularExpression('/@php\s*\(/', $source);
        self::assertSame(substr_count($source, '@php'), substr_count($source, '@endphp'));
        self::assertStringContainsString("$"."cmp = $"."analyse021d['comparaison'][$"."cle]", $source);
        self::assertStringContainsString("$"."ecart = $"."analyse021d['controles021d'][$"."code]", $source);
    }

    public function test_compilation_blade_genere_du_php_syntaxiquement_valide(): void
    {
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $compiled = $compiler->compileString(self::source());
        self::assertStringNotContainsString('@php(', $compiled);
        // TOKEN_PARSE fait analyser le PHP par le parseur PHP, sans exécuter la vue
        // ni charger des données ou modifier une base MySQL.
        // Il détecte notamment les directives @if/@foreach non refermées.
        $tokens = token_get_all($compiled, TOKEN_PARSE);
        self::assertNotEmpty($tokens);
    }
}
