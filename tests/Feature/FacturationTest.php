<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class FacturationTest extends TestCase
{
    use RefreshDatabase;

    private function societe(string $code): int
    {
        return (int) DB::table('societes')->insertGetId([
            'code' => $code, 'nom' => 'Société '.$code, 'tva_taux' => '0.2000',
        ]);
    }

    private function utilisateur(int $societe, string $role = 'comptable'): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Test finance', 'email' => uniqid('f', true).'@example.test',
            'password_hash' => password_hash('MotDePasse123456!', PASSWORD_ARGON2ID),
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $id, 'societe_id' => $societe, 'role' => $role,
        ]);
        return User::findOrFail($id);
    }

    private function client(int $societe, string $code): int
    {
        return (int) DB::table('clients')->insertGetId([
            'societe_id' => $societe, 'code' => $code, 'nom' => 'Client '.$code,
        ]);
    }

    private function facture(int $client, string $numero, string $montant = '100.00'): array
    {
        return [
            'numero' => $numero, 'date_facture' => '2026-10-01',
            'client_id' => $client, 'montant_ht' => $montant, 'origine' => 'facture',
        ];
    }

    public function test_tva_automatique_et_solde_sql(): void
    {
        $societe = $this->societe('FINA');
        $client = $this->client($societe, 'A01');
        $this->actingAs($this->utilisateur($societe))
            ->withSession(['societe_active_id' => $societe]);
        $this->post(route('factures.store'), $this->facture($client, 'A-2026-01', '100000.00'))
            ->assertRedirect();
        $this->assertDatabaseHas('factures', [
            'societe_id' => $societe, 'numero' => 'A-2026-01',
            'montant_ht' => '100000.00', 'tva' => '20000.00',
        ]);
        $calcul = DB::table('v_factures_calc')->where('societe_id', $societe)
            ->where('numero', 'A-2026-01')->first();
        $this->assertNotNull($calcul);
        $this->assertSame('120000.00', (string) $calcul->ttc);
        $this->assertDatabaseHas('audit_log', ['societe_id' => $societe, 'table_name' => 'factures', 'action' => 'create']);
    }

    public function test_paiement_avant_facture_puis_facture_creee(): void
    {
        $societe = $this->societe('FINB');
        $client = $this->client($societe, 'B01');
        $this->actingAs($this->utilisateur($societe))
            ->withSession(['societe_active_id' => $societe]);
        $this->post(route('encaissements.store'), [
            'date_encaissement' => '2026-10-02', 'numero_facture' => 'B-001',
            'montant' => '60.00', 'statut' => 'credite',
        ])->assertRedirect();
        $this->get(route('encaissements.a-creer'))->assertOk()->assertSee('B-001');
        $this->post(route('factures.store'), $this->facture($client, 'B-001'))
            ->assertRedirect();
        $this->get(route('encaissements.a-creer'))->assertDontSee('B-001');
        $calcul = DB::table('v_factures_calc')->where('numero', 'B-001')->first();
        $this->assertSame('60.00', (string) $calcul->encaisse);
    }

    public function test_paiement_rejete_n_est_pas_compte(): void
    {
        $societe = $this->societe('FINC');
        $client = $this->client($societe, 'C01');
        $this->actingAs($this->utilisateur($societe))
            ->withSession(['societe_active_id' => $societe]);
        $this->post(route('factures.store'), $this->facture($client, 'C-001'))
            ->assertRedirect();
        $this->post(route('encaissements.store'), [
            'date_encaissement' => '2026-10-05', 'numero_facture' => 'C-001',
            'montant' => '50.00', 'statut' => 'rejete',
        ])->assertRedirect();
        $calcul = DB::table('v_factures_calc')->where('numero', 'C-001')->first();
        $this->assertSame('0.00', (string) $calcul->encaisse);
    }

    public function test_credit_global_impute_sur_la_plus_ancienne_facture(): void
    {
        $societe = $this->societe('FIND');
        $client = $this->client($societe, 'D01');
        $this->actingAs($this->utilisateur($societe))
            ->withSession(['societe_active_id' => $societe]);
        foreach (['D-001' => '2026-01-01', 'D-002' => '2026-02-01'] as $numero => $date) {
            $facture = $this->facture($client, $numero);
            $facture['date_facture'] = $date;
            $facture['tva'] = '0.00';
            $this->post(route('factures.store'), $facture)->assertRedirect();
        }
        $this->post(route('avoirs.store'), [
            'numero' => 'AV-D-01', 'date_avoir' => '2026-02-15',
            'client_id' => $client, 'montant' => '50.00',
        ])->assertRedirect();
        $factures = DB::table('v_factures_calc')->where('societe_id', $societe)
            ->orderBy('date_facture')->get();
        $this->assertSame('50.00', (string) $factures[0]->reste_net);
        $this->assertSame('100.00', (string) $factures[1]->reste_net);
    }

    public function test_trop_percu_devient_credit_client(): void
    {
        $societe = $this->societe('FINH');
        $client = $this->client($societe, 'H01');
        $this->actingAs($this->utilisateur($societe))
            ->withSession(['societe_active_id' => $societe]);
        $facture = $this->facture($client, 'H-001');
        $facture['tva'] = '0.00';
        $this->post(route('factures.store'), $facture)->assertRedirect();
        $this->post(route('encaissements.store'), [
            'date_encaissement' => '2026-10-02', 'numero_facture' => 'H-001',
            'montant' => '150.00', 'statut' => 'credite',
        ])->assertRedirect();
        $calcul = DB::table('v_factures_calc')->where('societe_id', $societe)
            ->where('numero', 'H-001')->first();
        $this->assertSame('-50.00', (string) $calcul->reste_net);
        $this->assertSame('credit_client', $calcul->statut);
    }

    public function test_reprise_exclue_de_la_facturation_annuelle_mais_incluse_dans_le_solde(): void
    {
        $societe = $this->societe('FINI');
        $client = $this->client($societe, 'I01');
        $this->actingAs($this->utilisateur($societe))
            ->withSession(['societe_active_id' => $societe]);
        $facture = $this->facture($client, 'REP-I01-30J');
        $facture['origine'] = 'reprise_solde';
        $facture['tva'] = '0.00';
        $facture['date_facture'] = date('Y-m-d');
        $this->post(route('factures.store'), $facture)->assertRedirect();
        $this->get(route('tableau-de-bord'))->assertOk()->assertSee('0 Ar');
        $calcul = DB::table('v_factures_calc')->where('societe_id', $societe)
            ->where('numero', 'REP-I01-30J')->first();
        $this->assertSame('100.00', (string) $calcul->reste_net);
    }

    public function test_acces_inter_societe_refuse_pour_facture_et_avoir(): void
    {
        $a = $this->societe('FINE');
        $b = $this->societe('FINF');
        $clientA = $this->client($a, 'E01');
        $clientB = $this->client($b, 'F01');
        $factureB = DB::table('factures')->insertGetId([
            'societe_id' => $b, 'numero' => 'X-OTHER', 'date_facture' => '2026-10-01',
            'client_id' => $clientB, 'montant_ht' => '100.00', 'tva' => '20.00',
        ]);
        $this->actingAs($this->utilisateur($a))
            ->withSession(['societe_active_id' => $a]);
        $this->get(route('factures.show', $factureB))->assertNotFound();
        $this->post(route('factures.store'), $this->facture($clientB, 'A-TRY'))
            ->assertSessionHasErrors('client_id');
        $this->post(route('avoirs.store'), [
            'numero' => 'AV-TRY', 'date_avoir' => '2026-10-02',
            'facture_numero' => 'X-OTHER', 'client_id' => $clientA, 'montant' => '10.00',
        ])->assertSessionHasErrors('facture_numero');
    }

    public function test_un_lecteur_ne_peut_pas_creer_de_piece(): void
    {
        $societe = $this->societe('FING');
        $client = $this->client($societe, 'G01');
        $this->actingAs($this->utilisateur($societe, 'lecteur'))
            ->withSession(['societe_active_id' => $societe]);
        $this->post(route('factures.store'), $this->facture($client, 'G-001'))
            ->assertForbidden();
        $this->post(route('encaissements.store'), [
            'date_encaissement' => '2026-10-01', 'montant' => '20.00',
            'statut' => 'credite',
        ])->assertForbidden();
        $this->post(route('avoirs.store'), [
            'numero' => 'AV-G', 'date_avoir' => '2026-10-01',
            'client_id' => $client, 'montant' => '10.00',
        ])->assertForbidden();
    }
}
