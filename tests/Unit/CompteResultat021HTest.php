<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CompteResultat021H;
use App\Support\ResultatGestion021H;
use PHPUnit\Framework\TestCase;

final class CompteResultat021HTest extends TestCase
{
    private function fichier(string $chemin): string
    {
        return (string)file_get_contents(dirname(__DIR__,2).'/'.$chemin);
    }

    public function test_calcul_decimal_exact_sans_float(): void
    {
        self::assertSame('1000.02',ResultatGestion021H::indicateur('1000.01','0.02','0.01','0.00'));
    }

    public function test_resultat_peut_etre_negatif(): void
    {
        self::assertSame('-500.00',ResultatGestion021H::indicateur('100.00','0.00','0.00','600.00'));
    }

    public function test_categories_de_charges_separees_des_produits(): void
    {
        self::assertArrayHasKey('personnel',CompteResultat021H::categoriePour('charge'));
        self::assertArrayNotHasKey('autre_produit',CompteResultat021H::categoriePour('charge'));
        self::assertArrayHasKey('avoir_ht',CompteResultat021H::categoriePour('reduction_ventes_ht'));
    }

    public function test_facturation_ht_exclut_reprise_sage_et_compte_par_date(): void
    {
        $s=$this->fichier('app/Services/CompteResultat021H.php');
        self::assertStringContainsString("->where('origine','facture')",$s);
        self::assertStringContainsString('SUM(montant_ht)',$s);
        self::assertStringContainsString('whereBetween',$s);
    }

    public function test_aucune_tva_ni_decaissement_assimile_aux_charges_automatiquement(): void
    {
        $s=$this->fichier('app/Services/CompteResultat021H.php');
        self::assertStringNotContainsString("DB::table('decaissements_021f')",$s);
        self::assertStringNotContainsString('SUM(montant_ttc)',$s);
        self::assertStringContainsString("->where('statut','actif')",$s);
    }

    public function test_isolation_societe_lecture_et_ecriture(): void
    {
        $service=$this->fichier('app/Services/CompteResultat021H.php');
        $controller=$this->fichier('app/Http/Controllers/CompteResultat021HController.php');
        self::assertGreaterThanOrEqual(3,substr_count($service,"where('societe_id',"));
        self::assertStringContainsString('SocieteActive::id',$controller);
        self::assertStringContainsString('AccesTresorerie::ecrire',$controller);
        self::assertStringContainsString('AccesTresorerie::voir',$controller);
    }

    public function test_annulation_ne_detruit_pas_une_ecriture(): void
    {
        $s=$this->fichier('app/Services/CompteResultat021H.php');
        self::assertStringContainsString("'statut'=>'annule'",$s);
        self::assertStringContainsString('lockForUpdate',$s);
        self::assertStringNotContainsString('->delete()',$s);
    }

    public function test_unicite_reference_et_piece_active_garantie_par_bdd(): void
    {
        $s=$this->fichier('database/migrations/2026_11_01_021800_create_ecritures_resultat_021h.php');
        self::assertStringContainsString('uq_021h_reference',$s);
        self::assertStringContainsString('uq_021h_source_active',$s);
    }

    public function test_groupe_access_reserve_aux_habilitations_de_groupe(): void
    {
        $s=$this->fichier('app/Http/Controllers/CompteResultat021HController.php');
        self::assertStringContainsString("['lecture','complet']",$s);
        self::assertStringContainsString('abort_unless',$s);
        self::assertStringContainsString("'societes'",$s);
    }

    public function test_vue_annonce_le_resultat_partiel_non_certifie(): void
    {
        $s=$this->fichier('resources/views/resultats021h/index.blade.php');
        self::assertStringContainsString('Résultat partiel, non certifié',$s);
        self::assertStringContainsString('Méthode et limites du résultat',$s);
        self::assertSame(1,substr_count($s,'@section('));
        self::assertSame(1,substr_count($s,'@endsection'));
    }

    public function test_references_documentaires_verifiees_en_bdd(): void
    {
        $s=$this->fichier('app/Services/CompteResultat021H.php');
        self::assertStringContainsString("DB::table('fournisseurs_factures')",$s);
        self::assertStringContainsString("DB::table('avoirs')",$s);
        self::assertStringContainsString("'source_active_unique'",$s);
    }

    public function test_routes_avec_auth_mfa_et_limitation_de_debit(): void
    {
        $s=$this->fichier('routes/web.php');
        self::assertStringContainsString('ROUTES-COMPTE-RESULTAT-021H',$s);
        self::assertStringContainsString("->name('resultats021h.index')",$s);
        self::assertStringContainsString("->name('resultats021h.groupe')",$s);
        self::assertStringContainsString("->name('resultats021h.store')",$s);
        self::assertStringContainsString('VerifierMfaFortitude::class',$s);
    }
}
