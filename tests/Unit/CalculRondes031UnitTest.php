<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CalculRondes031 as C;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class CalculRondes031UnitTest extends TestCase
{
    public function test_rondes_attendues_selon_la_frequence(): void
    {
        self::assertSame(4, C::attendues(480, 120), '8 h de présence, une ronde toutes les 2 h');
        self::assertSame(2, C::attendues(285, 120), 'une période incomplète ne compte pas');
        self::assertSame(0, C::attendues(119, 120));
        self::assertSame(1, C::attendues(120, 120), 'période exactement complète');
        self::assertSame(0, C::attendues(480, null), 'ronde ponctuelle : aucune attente');
        self::assertSame(0, C::attendues(480, 0));
        self::assertSame(0, C::attendues(0, 60));
        self::assertSame(0, C::attendues(-30, 60));
        self::assertSame(48, C::attendues(720, 15));
    }

    public function test_taux_de_realisation(): void
    {
        self::assertSame(75.0, C::taux(3, 4));
        self::assertSame(83.3, C::taux(5, 6));
        self::assertSame(100.0, C::taux(4, 4));
        self::assertSame(100.0, C::taux(7, 4), 'plafonné à 100 %');
        self::assertSame(0.0, C::taux(0, 4));
        self::assertNull(C::taux(0, 0), 'rien d’attendu : pas de taux');
        self::assertNull(C::taux(3, 0));
        self::assertSame(33.3, C::taux(1, 3));
    }

    public function test_statut_dune_execution_et_priorite_de_ticket(): void
    {
        self::assertSame('complete', C::statutExecution(5, 0));
        self::assertSame('incomplete', C::statutExecution(5, 1));
        self::assertSame('incomplete', C::statutExecution(5, 5));
        self::assertSame('incomplete', C::statutExecution(0, 0), 'une ronde sans point n’est jamais complète');
        self::assertSame('urgente', C::prioriteTicket('critique'));
        self::assertSame('haute', C::prioriteTicket('majeure'));
        self::assertSame('normale', C::prioriteTicket('mineure'));
        self::assertSame('normale', C::prioriteTicket('inconnue'));
    }

    public function test_vues_routes_et_fournisseur_en_place(): void
    {
        $racine = dirname(__DIR__, 2);
        $fichiers = glob($racine.'/resources/views/gardiennage031/*.blade.php');
        self::assertCount(7, $fichiers);
        foreach (array_merge($fichiers, glob($racine.'/resources/views/gardiennage030/*.blade.php')) as $f) {
            $source = (string) file_get_contents($f);
            self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE), basename($f));
            self::assertStringNotContainsString('{!!', $source, basename($f));
            self::assertSame(0, preg_match('/[A-Za-z0-9_]@(?:if|foreach|forelse|else|endif|endforeach|empty)\b/', $source), basename($f).' : directive Blade collée à un mot');
        }
        $provider = (string) file_get_contents($racine.'/app/Providers/Gardiennage030ServiceProvider.php');
        self::assertStringContainsString('gardiennage030.php', $provider);
        self::assertStringContainsString('gardiennage031.php', $provider);
        self::assertStringContainsString('routesAreCached', $provider);
        self::assertFileExists($racine.'/routes/gardiennage031.php');
    }
}
