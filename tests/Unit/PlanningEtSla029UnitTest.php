<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\SlaOperations029;
use App\Support\CalculPlanning029 as C;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class PlanningEtSla029UnitTest extends TestCase
{
    public function test_semaine_du_lundi_au_dimanche(): void
    {
        $s = C::semaine('2026-11-11'); // mercredi
        self::assertSame(['2026-11-09', '2026-11-15', '2026-11-02', '2026-11-16'], [$s['debut'], $s['fin'], $s['precedente'], $s['suivante']]);
        self::assertCount(7, $s['jours']);
        self::assertSame('2026-11-12', $s['jours'][3]);
        self::assertSame('2026-11-09', C::semaine('2026-11-15')['debut'], 'un dimanche appartient à la semaine qui finit ce jour-là');
        self::assertSame('2026-11-09', C::semaine('2026-11-09')['debut']);
        self::assertSame('2026-11-16', C::semaine('2026-11-16')['debut']);
        self::assertSame('2026-12-28', C::semaine('2027-01-01')['debut'], 'passage d’année');
    }

    public function test_chevauchement_de_plages(): void
    {
        self::assertTrue(C::chevauche('2026-11-10 10:00:00', 60, '2026-11-10 10:30:00', 60));
        self::assertTrue(C::chevauche('2026-11-10 10:30:00', 60, '2026-11-10 10:00:00', 60), 'symétrique');
        self::assertTrue(C::chevauche('2026-11-10 09:00:00', 240, '2026-11-10 10:00:00', 30), 'plage incluse');
        self::assertFalse(C::chevauche('2026-11-10 10:00:00', 60, '2026-11-10 11:00:00', 60), 'des plages qui se touchent ne se chevauchent pas');
        self::assertFalse(C::chevauche('2026-11-10 11:00:00', 60, '2026-11-10 10:00:00', 60));
        self::assertFalse(C::chevauche('2026-11-10 10:00:00', 60, '2026-11-11 10:00:00', 60));
        self::assertTrue(C::chevauche('2026-11-10 23:30:00', 90, '2026-11-11 00:15:00', 30), 'à cheval sur minuit');
        self::assertSame('2026-11-10 11:30:00', C::fin('2026-11-10 10:00:00', 90));
    }

    public function test_classement_des_delais_et_bornes(): void
    {
        self::assertSame('ok', C::classerSla(0.0, 24));
        self::assertSame('ok', C::classerSla(17.9, 24));
        self::assertSame('a_risque', C::classerSla(18.0, 24), '75 % du délai : à risque');
        self::assertSame('a_risque', C::classerSla(24.0, 24), 'à la limite exacte : pas encore en retard');
        self::assertSame('en_retard', C::classerSla(24.1, 24));
        self::assertSame('ok', C::classerSla(1.4, 2));
        self::assertSame('a_risque', C::classerSla(1.5, 2));
    }

    public function test_arrondi_au_quart_dheure_et_heures(): void
    {
        $t = static fn (string $d): string => C::arrondirQuartHeure(CarbonImmutable::parse($d))->format('H:i:s');
        self::assertSame('10:15:00', $t('2026-11-10 10:07:00'));
        self::assertSame('10:00:00', $t('2026-11-10 10:00:00'));
        self::assertSame('11:00:00', $t('2026-11-10 10:46:00'));
        self::assertSame('10:15:00', $t('2026-11-10 10:15:00'));
        self::assertSame('10:00:00', $t('2026-11-10 10:00:42'), 'les secondes sont ignorées');
        self::assertSame(1.5, C::heures('2026-11-10 10:00:00', '2026-11-10 11:30:00'));
        self::assertSame(25.0, C::heures('2026-11-10 10:00:00', '2026-11-11 11:00:00'));
    }

    public function test_cibles_par_defaut_coherentes(): void
    {
        foreach (SlaOperations029::DEFAUTS as $priorite => $d) {
            self::assertArrayHasKey($priorite, SlaOperations029::PRIORITES);
            self::assertLessThanOrEqual($d['resolution'], $d['prise_en_charge'], $priorite);
        }
        self::assertSame(['normale' => 24, 'haute' => 8, 'urgente' => 2], array_map(static fn (array $d): int => $d['prise_en_charge'], SlaOperations029::DEFAUTS));
        self::assertGreaterThan(SlaOperations029::DEFAUTS['haute']['resolution'], SlaOperations029::DEFAUTS['normale']['resolution']);
        self::assertGreaterThan(SlaOperations029::DEFAUTS['urgente']['resolution'], SlaOperations029::DEFAUTS['haute']['resolution']);
    }

    public function test_vues_compilent_et_sans_sortie_non_echappee(): void
    {
        $fichiers = glob(dirname(__DIR__, 2).'/resources/views/exploitation029/*.blade.php');
        self::assertCount(4, $fichiers);
        foreach ($fichiers as $f) {
            $source = (string) file_get_contents($f);
            self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE), basename($f));
            self::assertStringNotContainsString('{!!', $source, basename($f));
        }
    }

    public function test_fournisseur_et_scripts_en_place(): void
    {
        $racine = dirname(__DIR__, 2);
        $provider = (string) file_get_contents($racine.'/app/Providers/Exploitation028ServiceProvider.php');
        foreach (['InterventionPlanningObserver029', 'TicketObserver029', 'exploitation029.php'] as $m) {
            self::assertStringContainsString($m, $provider, $m);
        }
        self::assertStringContainsString("str_contains(\$contenu, 'operations.planning.index')", (string) file_get_contents($racine.'/apply_nav_029.php'));
        $edits = (string) file_get_contents($racine.'/apply_edits_029.php');
        self::assertStringContainsString('Déjà appliqué', $edits);
        self::assertStringContainsString('aucun fichier modifié', $edits);
        self::assertStringContainsString('edits029_', $edits);
    }
}
