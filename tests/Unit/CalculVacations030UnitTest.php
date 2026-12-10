<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CalculVacations030 as C;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class CalculVacations030UnitTest extends TestCase
{
    public function test_fenetre_de_jour_et_de_nuit(): void
    {
        self::assertSame(['debut' => '2026-11-10 08:00:00', 'fin' => '2026-11-10 16:00:00'], C::fenetre('2026-11-10', '08:00:00', '16:00:00'));
        self::assertSame(['debut' => '2026-11-10 18:00:00', 'fin' => '2026-11-11 06:00:00'], C::fenetre('2026-11-10', '18:00:00', '06:00:00'), 'une fin plus tôt que le début : le lendemain');
        self::assertSame(['debut' => '2026-12-31 22:00:00', 'fin' => '2027-01-01 06:00:00'], C::fenetre('2026-12-31', '22:00:00', '06:00:00'), 'passage d’année');
        self::assertSame('2026-11-11 00:00:00', C::fenetre('2026-11-10', '12:00:00', '00:00:00')['fin'], 'minuit = fin de journée');
        self::assertSame(12.0, C::heures(...array_values(C::fenetre('2026-11-10', '18:00:00', '06:00:00'))));
    }

    public function test_minutes_heures_et_retards(): void
    {
        self::assertSame(90, C::minutes('2026-11-10 08:00:00', '2026-11-10 09:30:00'));
        self::assertSame(1.5, C::heures('2026-11-10 08:00:00', '2026-11-10 09:30:00'));
        self::assertSame(8.33, C::heures('2026-11-10 08:00:00', '2026-11-10 16:20:00'));
        self::assertSame(0, C::retardMinutes('2026-11-10 08:00:00', '2026-11-10 07:50:00'), 'en avance : pas de retard');
        self::assertSame(0, C::retardMinutes('2026-11-10 08:00:00', null), 'pas encore pointé');
        self::assertSame(20, C::retardMinutes('2026-11-10 08:00:00', '2026-11-10 08:20:00'));
        self::assertFalse(C::enRetard('2026-11-10 08:00:00', '2026-11-10 08:15:00'), 'à la tolérance exacte : pas en retard');
        self::assertTrue(C::enRetard('2026-11-10 08:00:00', '2026-11-10 08:16:00'));
        self::assertFalse(C::enRetard('2026-11-10 08:00:00', null, '2026-11-10 08:10:00'), 'non pointé mais dans la tolérance');
        self::assertTrue(C::enRetard('2026-11-10 08:00:00', null, '2026-11-10 08:16:00'), 'non pointé après la tolérance');
        self::assertFalse(C::enRetard('2026-11-10 08:00:00', null, null), 'sans horloge : aucun jugement');
    }

    public function test_repos_minimal_entre_deux_vacations(): void
    {
        self::assertTrue(C::reposInsuffisant('2026-11-10 06:00:00', '2026-11-10 16:59:00'), '10 h 59 de repos');
        self::assertFalse(C::reposInsuffisant('2026-11-10 06:00:00', '2026-11-10 17:00:00'), '11 h exactement : suffisant');
        self::assertFalse(C::reposInsuffisant('2026-11-10 06:00:00', '2026-11-11 06:00:00'));
        self::assertTrue(C::reposInsuffisant('2026-11-10 06:00:00', '2026-11-10 05:00:00'), 'un chevauchement est un repos insuffisant');
    }

    public function test_charge_hebdomadaire_par_semaine_iso(): void
    {
        self::assertSame('2026-W46', C::semaineIso('2026-11-10'));
        self::assertSame('2026-W46', C::semaineIso('2026-11-15'), 'dimanche : même semaine');
        self::assertSame('2026-W47', C::semaineIso('2026-11-16'));
        self::assertSame('2026-W53', C::semaineIso('2027-01-01'), '1er janvier 2027 : semaine 53 de 2026');
        $h = C::heuresParSemaine([
            ['debut' => '2026-11-09 08:00:00', 'fin' => '2026-11-09 20:00:00'],
            ['debut' => '2026-11-15 22:00:00', 'fin' => '2026-11-16 06:00:00'],   // dimanche soir : compte dans la semaine de son début
            ['debut' => '2026-11-16 08:00:00', 'fin' => '2026-11-16 16:00:00'],
        ]);
        self::assertSame(['2026-W46' => 20.0, '2026-W47' => 8.0], $h);
        self::assertSame([], C::heuresParSemaine([]));
        self::assertSame([15, 11, 48.0, 2], [C::TOLERANCE_RETARD_MIN, C::REPOS_MIN_HEURES, C::HEURES_HEBDO_ALERTE, C::POINTAGE_AVANCE_HEURES]);
    }

    public function test_vues_scripts_et_fournisseur_en_place(): void
    {
        $racine = dirname(__DIR__, 2);
        $fichiers = glob($racine.'/resources/views/gardiennage030/*.blade.php');
        self::assertCount(7, $fichiers);
        foreach ($fichiers as $f) {
            $source = (string) file_get_contents($f);
            self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE), basename($f));
            self::assertStringNotContainsString('{!!', $source, basename($f));
            self::assertSame(0, preg_match('/[A-Za-z0-9_]@(?:if|foreach|forelse|else|endif|endforeach)\b/', $source), basename($f).' : directive Blade collée à un mot');
        }
        self::assertStringContainsString('Gardiennage030ServiceProvider', (string) file_get_contents($racine.'/bootstrap/providers.php'));
        self::assertStringContainsString('routesAreCached', (string) file_get_contents($racine.'/app/Providers/Gardiennage030ServiceProvider.php'));
        self::assertStringContainsString("str_contains(\$contenu, 'operations.garde.index')", (string) file_get_contents($racine.'/apply_nav_030.php'));
        $edits = (string) file_get_contents($racine.'/apply_edits_030.php');
        self::assertStringContainsString('Déjà appliqué', $edits);
        self::assertStringContainsString('edits030_', $edits);
    }
}
