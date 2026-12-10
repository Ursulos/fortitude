<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class CatalogueStructure021Test extends TestCase
{
    private function lire(string $chemin): string
    {
        $fichier = dirname(__DIR__, 2).'/'.$chemin;
        self::assertFileExists($fichier);
        return (string) file_get_contents($fichier);
    }

    public function test_routes_catalogue_protegees_par_auth_et_mfa(): void
    {
        $code = $this->lire('routes/web.php');
        self::assertStringContainsString("VerifierMfaFortitude::class, LectureGroupeSeulement::class", $code);
        foreach (['catalogue021.index', 'catalogue021.store', 'catalogue021.edit', 'catalogue021.update', 'catalogue021.statut'] as $nom) {
            self::assertStringContainsString("->name('".$nom."')", $code);
        }
    }

    public function test_schema_indexe_par_societe_et_unique_par_societe(): void
    {
        $code = $this->lire('database/migrations/2026_11_01_021000_create_catalogue_references_021.php');
        self::assertStringContainsString("$".'table->unique([\'societe_id\', \'code\']', $code);
        self::assertStringContainsString("$".'table->foreign(\'societe_id\'', $code);
        self::assertStringContainsString("$".'table->decimal(\'prix_ht\', 15, 2)', $code);
        self::assertStringContainsString("$".'table->decimal(\'tva_taux\', 5, 4)', $code);
    }

    public function test_permissions_groupe_lecture_ne_peut_pas_ecrire(): void
    {
        $code = $this->lire('app/Support/AccesCatalogue021.php');
        self::assertStringContainsString("$".'user->acces_groupe === \'lecture\'', $code);
        self::assertStringContainsString("->where('societe_id', $".'societe)', $code);
        self::assertStringContainsString("['direction', 'commercial']", $code);
    }

    public function test_controller_impose_societe_active_sur_toutes_les_requetes(): void
    {
        $code = $this->lire('app/Http/Controllers/Catalogue021Controller.php');
        self::assertStringContainsString('SocieteActive::id(', $code);
        self::assertGreaterThanOrEqual(7, substr_count($code, "->where('societe_id', $".'societe)'));
        self::assertStringContainsString('lockForUpdate()', $code);
    }

    public function test_pas_de_modification_des_factures_et_audit_transactionnel(): void
    {
        $code = $this->lire('app/Http/Controllers/Catalogue021Controller.php');
        self::assertStringNotContainsString("DB::table('factures')", $code);
        self::assertStringContainsString('DB::transaction(', $code);
        self::assertStringContainsString("DB::table('audit_log')->insert", $code);
    }

    public function test_ux_repliable_et_pagination(): void
    {
        $vue = $this->lire('resources/views/catalogue021/index.blade.php');
        self::assertStringContainsString('<details', $vue);
        self::assertStringContainsString('paginate(15)', $this->lire('app/Http/Controllers/Catalogue021Controller.php'));
        self::assertStringContainsString('Consultation seule', $vue);
    }
}
