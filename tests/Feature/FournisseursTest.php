<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class FournisseursTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function societe(string $code, int $delai = 30, int $alerte = 7): int
    {
        return (int) DB::table('societes')->insertGetId([
            'code' => $code, 'nom' => 'Société '.$code,
            'delai_fournisseur_jours' => $delai, 'alerte_fournisseur_jours' => $alerte,
        ]);
    }

    private function utilisateur(int $societe, string $role = 'comptable'): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Test fournisseur', 'email' => uniqid('sup', true).'@example.test',
            'password_hash' => password_hash('MotDePasseLong123!', PASSWORD_ARGON2ID),
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $id, 'societe_id' => $societe, 'role' => $role,
        ]);
        return User::findOrFail($id);
    }

    private function facture(int $societe, string $reference, string $date, string $ttc = '100.00', ?int $delai = null): int
    {
        return (int) DB::table('fournisseurs_factures')->insertGetId([
            'societe_id' => $societe, 'reference' => $reference, 'fournisseur' => 'Prestataire de test',
            'date_facture' => $date, 'montant_ttc' => $ttc, 'delai_jours' => $delai,
        ]);
    }

    public function test_creation_isolement_et_echeance_par_defaut(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $societe = $this->societe('SUPA');
        $this->actingAs($this->utilisateur($societe))->withSession(['societe_active_id' => $societe]);
        $this->post(route('fournisseurs.store'), [
            'reference' => 'FOU-001', 'fournisseur' => 'Fournisseur Alpha',
            'date_facture' => '2026-10-01', 'montant_ttc' => '120000.00',
        ])->assertRedirect();
        $ligne = DB::table('fournisseurs_factures')->where('societe_id', $societe)->first();
        $this->assertNotNull($ligne);
        $this->assertSame('0.00', (string) $ligne->montant_paye);
        $this->assertDatabaseHas('audit_log', ['societe_id' => $societe, 'action' => 'create', 'table_name' => 'fournisseurs_factures']);
        $this->get(route('fournisseurs.index'))->assertOk()->assertSee('Fournisseur Alpha')->assertSee('Échéance proche');
    }

    public function test_statuts_echu_proche_et_solde(): void
    {
        Carbon::setTestNow('2026-10-29 12:00:00');
        $societe = $this->societe('SUPB');
        $this->facture($societe, 'RET', '2026-09-01');
        $this->facture($societe, 'PRO', '2026-10-27', '100.00', 7);
        $this->facture($societe, 'NOR', '2026-10-29', '100.00', 30);
        $this->actingAs($this->utilisateur($societe))->withSession(['societe_active_id' => $societe]);
        $this->get(route('fournisseurs.index', ['statut' => 'en_retard']))->assertOk()->assertSee('RET')->assertDontSee('PRO');
        $this->get(route('fournisseurs.index', ['statut' => 'echeance_proche']))->assertOk()->assertSee('PRO')->assertDontSee('RET');
        $this->get(route('fournisseurs.index', ['statut' => 'a_jour']))->assertOk()->assertSee('NOR')->assertDontSee('RET');
    }

    public function test_paiement_partiel_et_total_sont_audites(): void
    {
        $societe = $this->societe('SUPC');
        $id = $this->facture($societe, 'PAIE', '2026-10-01', '120000.00');
        $this->actingAs($this->utilisateur($societe))->withSession(['societe_active_id' => $societe]);
        $this->post(route('fournisseurs.payer', $id), [
            'date_paiement' => '2026-10-28', 'montant' => '50000.00',
        ])->assertRedirect();
        $this->assertDatabaseHas('fournisseurs_factures', ['id' => $id, 'montant_paye' => '50000.00']);
        $this->post(route('fournisseurs.payer', $id), [
            'date_paiement' => '2026-10-29', 'montant' => '70000.00',
        ])->assertRedirect();
        $this->assertDatabaseHas('fournisseurs_factures', ['id' => $id, 'montant_paye' => '120000.00']);
        $this->assertSame(2, DB::table('audit_log')->where('table_name', 'fournisseurs_factures')->where('row_id', $id)->where('action','update')->count());
        $this->get(route('fournisseurs.show', $id))->assertOk()->assertSee('Soldé');
    }

    public function test_versement_superieur_au_reste_est_refuse(): void
    {
        $societe = $this->societe('SUPD');
        $id = $this->facture($societe, 'EXCES', '2026-10-01');
        $this->actingAs($this->utilisateur($societe))->withSession(['societe_active_id' => $societe]);
        $this->post(route('fournisseurs.payer', $id), [
            'date_paiement' => '2026-10-29', 'montant' => '100.01',
        ])->assertSessionHasErrors('montant');
        $this->assertDatabaseHas('fournisseurs_factures', ['id' => $id, 'montant_paye' => '0.00']);
    }

    public function test_lecteur_ne_peut_ni_creer_ni_payer(): void
    {
        $societe = $this->societe('SUPE');
        $id = $this->facture($societe, 'READ', '2026-10-01');
        $this->actingAs($this->utilisateur($societe, 'lecteur'))->withSession(['societe_active_id' => $societe]);
        $this->get(route('fournisseurs.index'))->assertOk();
        $this->post(route('fournisseurs.store'), [
            'reference' => 'REJ', 'fournisseur' => 'Interdit',
            'date_facture' => '2026-10-01', 'montant_ttc' => '100.00',
        ])->assertForbidden();
        $this->post(route('fournisseurs.payer', $id), [
            'date_paiement' => '2026-10-29', 'montant' => '50.00',
        ])->assertForbidden();
    }

    public function test_facture_autre_societe_inaccessible(): void
    {
        $a = $this->societe('SUPF');
        $b = $this->societe('SUPG');
        $id = $this->facture($b, 'SECRET', '2026-10-01');
        $this->actingAs($this->utilisateur($a))->withSession(['societe_active_id' => $a]);
        $this->get(route('fournisseurs.index'))->assertDontSee('SECRET');
        $this->get(route('fournisseurs.show', $id))->assertNotFound();
        $this->post(route('fournisseurs.payer', $id), [
            'date_paiement' => '2026-10-29', 'montant' => '10.00',
        ])->assertNotFound();
    }
}
