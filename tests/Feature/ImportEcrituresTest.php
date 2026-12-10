<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\ImporterEcrituresCsv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ImportEcrituresTest extends TestCase
{
    use RefreshDatabase;

    private function societe(string $code): int
    {
        return (int) DB::table('societes')->insertGetId([
            'code' => $code, 'nom' => 'Société '.$code, 'tva_taux' => '0.2000',
        ]);
    }

    private function utilisateur(int $societe, string $role): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'nom' => 'Test import', 'email' => uniqid('import_', true).'@example.test',
            'password_hash' => password_hash('Test12345678!', PASSWORD_ARGON2ID),
            'acces_groupe' => 'aucun',
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $id, 'societe_id' => $societe, 'role' => $role,
        ]);
        return User::findOrFail($id);
    }

    private function fichier(string $donnees): string
    {
        $fichier = tempnam(sys_get_temp_dir(), 'fortitude_csv_');
        file_put_contents($fichier, $donnees);
        return $fichier;
    }

    public function test_previsualisation_factures_sans_ecriture_et_tva_exacte(): void
    {
        $societe = $this->societe('IC01');
        DB::table('clients')->insert(['societe_id' => $societe, 'code' => 'C1', 'nom' => 'Client test']);
        $csv = "numero;date_facture;code_client;montant_ht;tva;delai_jours;origine;type_service;periode_facturee;observations\n"
            ."F1;2026-10-01;C1;100.00;;30;facture;;;\n";
        $chemin = $this->fichier($csv);
        try {
            $rapport = app(ImporterEcrituresCsv::class)->analyser($chemin, 'factures', $societe);
            $this->assertSame(1, $rapport['total']);
            $this->assertSame([], $rapport['erreurs']);
            $this->assertSame('20.00', $rapport['lignes'][0]['tva']);
            $this->assertSame(0, DB::table('factures')->count());
        } finally {
            unlink($chemin);
        }
    }

    public function test_code_client_autre_societe_refuse(): void
    {
        $a = $this->societe('IC02');
        $b = $this->societe('IC03');
        DB::table('clients')->insert(['societe_id' => $b, 'code' => 'SECRET', 'nom' => 'Autre société']);
        $csv = "numero;date_facture;code_client;montant_ht;tva;delai_jours;origine;type_service;periode_facturee;observations\n"
            ."F2;2026-10-01;SECRET;100.00;20.00;30;facture;;;\n";
        $chemin = $this->fichier($csv);
        try {
            $rapport = app(ImporterEcrituresCsv::class)->analyser($chemin, 'factures', $a);
            $this->assertCount(1, $rapport['erreurs']);
            $this->assertSame([], $rapport['lignes']);
        } finally {
            unlink($chemin);
        }
    }

    public function test_doublon_reference_paiement_refuse(): void
    {
        $societe = $this->societe('IC04');
        DB::table('encaissements')->insert([
            'societe_id' => $societe, 'date_encaissement' => '2026-10-01',
            'reference' => 'REF1', 'montant' => '10.00',
        ]);
        $csv = "date_encaissement;numero_facture;reference;montant;statut;mode_paiement;observations\n"
            ."2026-10-02;F-1;REF1;10.00;credite;virement;\n";
        $chemin = $this->fichier($csv);
        try {
            $rapport = app(ImporterEcrituresCsv::class)->analyser($chemin, 'encaissements', $societe);
            $this->assertCount(1, $rapport['erreurs']);
        } finally {
            unlink($chemin);
        }
    }

    public function test_role_lecteur_refuse_l_import(): void
    {
        $societe = $this->societe('IC05');
        $this->actingAs($this->utilisateur($societe, 'lecteur'))
            ->withSession(['societe_active_id' => $societe]);
        $this->get(route('imports-financiers.index'))->assertForbidden();
        $this->post(route('imports-financiers.charger'), [
            'type' => 'factures',
            'fichier' => UploadedFile::fake()->createWithContent('test.csv', 'numero;date_facture'),
        ])->assertForbidden();
    }

    public function test_previsualisation_puis_confirmation_importe_une_fois(): void
    {
        $societe = $this->societe('IC06');
        DB::table('clients')->insert(['societe_id' => $societe, 'code' => 'C1', 'nom' => 'Client test']);
        $this->actingAs($this->utilisateur($societe, 'comptable'))
            ->withSession(['societe_active_id' => $societe]);
        $csv = "numero;date_facture;code_client;montant_ht;tva;delai_jours;origine;type_service;periode_facturee;observations\n"
            ."F-CHECK;2026-10-01;C1;100.00;20.00;30;facture;;;\n";
        $this->post(route('imports-financiers.charger'), [
            'type' => 'factures',
            'fichier' => UploadedFile::fake()->createWithContent('test.csv', $csv),
        ])->assertRedirect(route('imports-financiers.apercu'));
        $this->get(route('imports-financiers.apercu'))->assertOk()->assertSee('Confirmation');
        $this->assertDatabaseMissing('factures', ['societe_id' => $societe, 'numero' => 'F-CHECK']);
        $attente = session('fortitude_import_006');
        $this->assertIsArray($attente);
        $this->post(route('imports-financiers.confirmer'), [
            'jeton' => $attente['jeton'], 'confirmation' => '1',
        ])->assertRedirect(route('imports-financiers.index'));
        $this->assertDatabaseHas('factures', ['societe_id' => $societe, 'numero' => 'F-CHECK']);
        $this->post(route('imports-financiers.confirmer'), [
            'jeton' => $attente['jeton'], 'confirmation' => '1',
        ])->assertSessionHasErrors('import');
        $this->assertSame(1, DB::table('factures')->where('societe_id', $societe)->count());
    }
}
