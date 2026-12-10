<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ClientsTest extends TestCase
{
    use RefreshDatabase;

    private function societe(string $code): int
    {
        return (int) DB::table('societes')->insertGetId(['code' => $code, 'nom' => 'Société '.$code]);
    }

    private function utilisateur(int $societeId, string $role = 'direction', string $accesGroupe = 'aucun'): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Utilisateur test', 'email' => uniqid('user', true).'@example.test',
            'password_hash' => password_hash('UnMotDePasseDeTest123!', PASSWORD_ARGON2ID),
            'acces_groupe' => $accesGroupe, 'actif' => 1,
        ]);
        DB::table('user_societes')->insert(['user_id' => $id, 'societe_id' => $societeId, 'role' => $role]);
        return User::query()->findOrFail($id);
    }

    public function test_une_direction_cree_un_client_dans_sa_societe(): void
    {
        $societeId = $this->societe('TST001');
        $utilisateur = $this->utilisateur($societeId);
        $this->actingAs($utilisateur)->withSession(['societe_active_id' => $societeId])
            ->post(route('clients.store'), [
                'code' => 'C999', 'nom' => 'Entreprise fictive', 'actif' => '1',
            ])->assertRedirect();
        $this->assertDatabaseHas('clients', ['code' => 'C999', 'societe_id' => $societeId]);
        $this->assertDatabaseHas('audit_log', ['table_name' => 'clients', 'action' => 'create', 'societe_id' => $societeId]);
    }

    public function test_un_lecteur_ne_peut_pas_creer_de_client(): void
    {
        $societeId = $this->societe('TST002');
        $utilisateur = $this->utilisateur($societeId, 'lecteur');
        $this->actingAs($utilisateur)->withSession(['societe_active_id' => $societeId])
            ->post(route('clients.store'), ['code' => 'C900', 'nom' => 'Interdit', 'actif' => '1'])
            ->assertForbidden();
        $this->assertDatabaseMissing('clients', ['code' => 'C900']);
    }

    public function test_l_acces_a_un_client_d_une_autre_societe_est_introuvable(): void
    {
        $societeA = $this->societe('TST003');
        $societeB = $this->societe('TST004');
        $utilisateur = $this->utilisateur($societeA);
        $idClientB = DB::table('clients')->insertGetId([
            'societe_id' => $societeB, 'code' => 'AUTRE', 'nom' => 'Client confidentiel',
        ]);
        $this->actingAs($utilisateur)->withSession(['societe_active_id' => $societeA])
            ->get(route('clients.show', $idClientB))->assertNotFound();
    }

    public function test_une_agence_d_une_autre_societe_est_refusee(): void
    {
        $societeA = $this->societe('TST005');
        $societeB = $this->societe('TST006');
        $utilisateur = $this->utilisateur($societeA);
        $agenceB = DB::table('agences')->insertGetId([
            'societe_id' => $societeB, 'code' => 'B01', 'nom' => 'Autre agence',
        ]);
        $this->actingAs($utilisateur)->withSession(['societe_active_id' => $societeA])
            ->post(route('clients.store'), [
                'code' => 'C901', 'nom' => 'Tentative', 'agence_id' => $agenceB, 'actif' => '1',
            ])->assertSessionHasErrors('agence_id');
    }
}
