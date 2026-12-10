<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ModulesSocietes022;
use PHPUnit\Framework\TestCase;

final class ModulesSocietes022UnitTest extends TestCase
{
    public function test_routes_stock_et_resiliations_separees(): void
    {
        self::assertSame('stock', ModulesSocietes022::moduleRoute('stock021i.mouvement'));
        self::assertSame('resiliations', ModulesSocietes022::moduleRoute('resiliations021j.restituer'));
        self::assertSame('commercial', ModulesSocietes022::moduleRoute('performance021k.objectif'));
        self::assertSame('contrats', ModulesSocietes022::moduleRoute('contrats.planifier'));
    }

    public function test_routes_financieres_mappage_precis(): void
    {
        self::assertSame('facturation', ModulesSocietes022::moduleRoute('factures.store'));
        self::assertSame('recouvrement', ModulesSocietes022::moduleRoute('pilotage021c.index'));
        self::assertSame('tresorerie', ModulesSocietes022::moduleRoute('tresorerie021g.index'));
        self::assertSame('resultats', ModulesSocietes022::moduleRoute('resultats021h.store'));
        self::assertSame('importations', ModulesSocietes022::moduleRoute('imports020.confirmer'));
    }

    public function test_routes_holding_societe_et_securite_hors_modules_locaux(): void
    {
        foreach (['tableau-de-bord','societe.changer','holding.index','groupe017.index',
            'direction021l.groupe','resultats021h.groupe','modules022.index','mfa.verifier'] as $route) {
            self::assertNull(ModulesSocietes022::moduleRoute($route));
        }
    }

    public function test_tous_les_modules_sont_distincts_et_valides(): void
    {
        self::assertCount(14, ModulesSocietes022::MODULES);
        self::assertCount(8, ModulesSocietes022::ROLES); // 024 : + juridique, intervenant
        self::assertNotContains('', array_values(ModulesSocietes022::MODULES));
    }

    public function test_route_inconnue_ne_donne_aucune_porte_privilegiee(): void
    {
        self::assertNull(ModulesSocietes022::moduleRoute('autre.quelconque'));
        self::assertNull(ModulesSocietes022::moduleRoute(null));
    }
}
