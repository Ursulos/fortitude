<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class RecouvrementTest extends TestCase
{
    use RefreshDatabase;

    private function societe(string $code): int
    {
        return (int) DB::table('societes')->insertGetId(['code' => $code, 'nom' => 'Test '.$code]);
    }

    private function client(int $societe, string $code): int
    {
        return (int) DB::table('clients')->insertGetId([
            'societe_id' => $societe, 'code' => $code, 'nom' => 'Client '.$code,
        ]);
    }

    private function utilisateur(int $societe, string $role = 'recouvrement'): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Test recouvrement',
            'email' => uniqid('rec', true).'@example.test',
            'password_hash' => password_hash('FortitudeTest123!', PASSWORD_ARGON2ID),
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $id, 'societe_id' => $societe, 'role' => $role,
        ]);
        return User::findOrFail($id);
    }

    private function facture(int $societe, int $client, string $numero, string $date): void
    {
        DB::table('factures')->insert([
            'societe_id' => $societe, 'client_id' => $client, 'numero' => $numero,
            'date_facture' => $date, 'montant_ht' => '100.00', 'tva' => '0.00',
        ]);
    }

    public function test_une_facture_future_n_entre_pas_dans_les_relances(): void
    {
        $societe = $this->societe('RECA');
        $client = $this->client($societe, 'FUT');
        $this->facture($societe, $client, 'FUT-001', '2099-12-01');
        DB::table('recouvrement_dossiers')->insert([
            'societe_id' => $societe, 'client_id' => $client,
            'prochaine_relance' => '2021-01-01',
        ]);
        $this->actingAs($this->utilisateur($societe))
            ->withSession(['societe_active_id' => $societe]);
        $this->get(route('recouvrement.index', ['suivi' => 'relance']))
            ->assertOk()->assertDontSee('Client FUT');
        $situation = DB::table('v_recouvrement_clients')->where('client_id', $client)->first();
        $this->assertNotNull($situation);
        $this->assertSame('0.00', (string) $situation->impaye_echu);
        $this->assertSame('100.00', (string) $situation->non_echu);
    }

    public function test_une_relance_due_sur_impaye_echu_est_affichee(): void
    {
        $societe = $this->societe('RECB');
        $client = $this->client($societe, 'ECH');
        $this->facture($societe, $client, 'ECH-001', '2020-01-01');
        DB::table('recouvrement_dossiers')->insert([
            'societe_id' => $societe, 'client_id' => $client,
            'prochaine_relance' => '2021-01-01',
        ]);
        $this->actingAs($this->utilisateur($societe))
            ->withSession(['societe_active_id' => $societe]);
        $this->get(route('recouvrement.index', ['suivi' => 'relance']))
            ->assertOk()->assertSee('Client ECH');
    }

    public function test_le_recouvreur_peut_saisir_un_dossier_et_une_action(): void
    {
        $societe = $this->societe('RECC');
        $client = $this->client($societe, 'ACT');
        $this->actingAs($this->utilisateur($societe))
            ->withSession(['societe_active_id' => $societe]);
        $this->put(route('recouvrement.dossier', $client), [
            'statut_dossier' => 'en_suivi', 'promesse_date' => '2026-11-15',
            'promesse_montant' => '20000.00', 'prochaine_relance' => '2026-11-16',
            'observations' => 'Rappel après rendez-vous',
        ])->assertRedirect();
        $this->post(route('recouvrement.actions.store', $client), [
            'date_action' => '2026-10-28', 'canal' => 'telephone',
            'commentaire' => 'Le client demande une relance demain.',
        ])->assertRedirect();
        $this->assertDatabaseHas('recouvrement_dossiers', [
            'societe_id' => $societe, 'client_id' => $client, 'statut_dossier' => 'en_suivi',
        ]);
        $this->assertDatabaseHas('actions_recouvrement', [
            'societe_id' => $societe, 'client_id' => $client,
            'commentaire' => 'Le client demande une relance demain.',
        ]);
        $this->assertDatabaseCount('audit_log', 2);
        $this->get(route('recouvrement.rapport', ['date' => '2026-10-28']))
            ->assertOk()->assertSee('Le client demande une relance demain.');
    }

    public function test_un_lecteur_ne_peut_pas_ecrire(): void
    {
        $societe = $this->societe('RECD');
        $client = $this->client($societe, 'LCT');
        $this->actingAs($this->utilisateur($societe, 'lecteur'))
            ->withSession(['societe_active_id' => $societe]);
        $this->get(route('recouvrement.index'))->assertOk();
        $this->post(route('recouvrement.actions.store', $client), [
            'date_action' => '2026-10-28', 'canal' => 'telephone',
            'commentaire' => 'Non autorisé',
        ])->assertForbidden();
    }

    public function test_un_client_d_une_autre_societe_est_inaccessible(): void
    {
        $a = $this->societe('RECE');
        $b = $this->societe('RECF');
        $clientB = $this->client($b, 'SECRET');
        $this->actingAs($this->utilisateur($a))
            ->withSession(['societe_active_id' => $a]);
        $this->get(route('recouvrement.show', $clientB))->assertNotFound();
        $this->put(route('recouvrement.dossier', $clientB), [
            'statut_dossier' => 'ouvert',
        ])->assertNotFound();
        $this->post(route('recouvrement.actions.store', $clientB), [
            'date_action' => '2026-10-28', 'commentaire' => 'Tentative interdite',
        ])->assertNotFound();
        $this->get(route('recouvrement.index'))->assertDontSee('Client SECRET');
    }
}
