<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ReclamationsTest extends TestCase
{
    use RefreshDatabase;

    private function societe(string $code): int
    {
        return (int) DB::table('societes')->insertGetId(['code' => $code, 'nom' => 'Société '.$code]);
    }

    private function utilisateur(int $societe, string $role = 'recouvrement'): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Agent de test',
            'email' => uniqid('rec', true).'@example.test',
            'password_hash' => password_hash('MotDePasseLong123!', PASSWORD_ARGON2ID),
            'acces_groupe' => 'aucun',
        ]);
        DB::table('user_societes')->insert(['user_id' => $id, 'societe_id' => $societe, 'role' => $role]);
        return User::findOrFail($id);
    }

    private function client(int $societe, string $code): int
    {
        return (int) DB::table('clients')->insertGetId([
            'societe_id' => $societe, 'code' => $code, 'nom' => 'Client '.$code,
        ]);
    }

    private function reclamation(int $societe, int $client, string $motif): int
    {
        return (int) DB::table('reclamations')->insertGetId([
            'societe_id' => $societe, 'client_id' => $client,
            'date_reclamation' => '2026-10-20', 'motif' => $motif, 'statut' => 'ouverte',
        ]);
    }

    public function test_un_agent_peut_creer_une_reclamation_puis_un_echange(): void
    {
        $societe = $this->societe('RCLA');
        $client = $this->client($societe, 'C-A');
        $this->actingAs($this->utilisateur($societe))
            ->withSession(['societe_active_id' => $societe]);

        $this->post(route('reclamations.store'), [
            'client_id' => $client,
            'date_reclamation' => '2026-10-29',
            'facture_numero' => 'FACT-001',
            'motif' => 'Facture contestée',
            'observations' => 'Demande de vérification.',
        ])->assertRedirect();

        $reclamation = DB::table('reclamations')->where('client_id', $client)->first();
        $this->assertNotNull($reclamation);
        $this->assertSame('ouverte', $reclamation->statut);
        $this->assertSame($societe, (int) $reclamation->societe_id);
        $this->assertDatabaseHas('audit_log', [
            'societe_id' => $societe, 'table_name' => 'reclamations', 'action' => 'create',
        ]);

        $this->post(route('reclamations.echanges.store', $reclamation->id), [
            'date_echange' => '2026-10-29T14:30', 'type_echange' => 'telephone',
            'contenu' => 'Échange avec le client : justificatif demandé.',
        ])->assertRedirect();
        $this->assertDatabaseHas('echanges_reclamations', [
            'societe_id' => $societe, 'reclamation_id' => $reclamation->id,
            'agent_id' => $this->app['auth']->id(),
        ]);
        $this->get(route('reclamations.show', $reclamation->id))
            ->assertOk()->assertSee('justificatif demandé');
    }

    public function test_les_statuts_et_leur_audit(): void
    {
        $societe = $this->societe('RCLB');
        $id = $this->reclamation($societe, $this->client($societe, 'C-B'), 'Retard');
        $this->actingAs($this->utilisateur($societe))
            ->withSession(['societe_active_id' => $societe]);
        $this->put(route('reclamations.statut', $id), ['statut' => 'resolue'])->assertRedirect();
        $this->assertDatabaseHas('reclamations', ['id' => $id, 'statut' => 'resolue']);
        $this->assertDatabaseHas('audit_log', [
            'table_name' => 'reclamations', 'row_id' => $id, 'action' => 'update',
        ]);
        $this->put(route('reclamations.statut', $id), ['statut' => 'invalide'])
            ->assertSessionHasErrors('statut');
    }

    public function test_un_lecteur_peut_consulter_mais_pas_modifier(): void
    {
        $societe = $this->societe('RCLC');
        $client = $this->client($societe, 'C-C');
        $id = $this->reclamation($societe, $client, 'Réclamation visible');
        $this->actingAs($this->utilisateur($societe, 'lecteur'))
            ->withSession(['societe_active_id' => $societe]);
        $this->get(route('reclamations.index'))->assertOk()->assertSee('Réclamation visible');
        $this->post(route('reclamations.store'), [
            'client_id' => $client, 'date_reclamation' => '2026-10-29', 'motif' => 'Interdit',
        ])->assertForbidden();
        $this->put(route('reclamations.statut', $id), ['statut' => 'fermee'])->assertForbidden();
        $this->post(route('reclamations.echanges.store', $id), [
            'date_echange' => '2026-10-29T09:00', 'type_echange' => 'telephone',
            'contenu' => 'Interdit',
        ])->assertForbidden();
    }

    public function test_les_reclamations_d_une_autre_societe_sont_inaccessibles(): void
    {
        $a = $this->societe('RCLD');
        $b = $this->societe('RCLE');
        $clientB = $this->client($b, 'C-B');
        $idB = $this->reclamation($b, $clientB, 'Motif confidentiel');
        $this->actingAs($this->utilisateur($a))
            ->withSession(['societe_active_id' => $a]);

        $this->get(route('reclamations.index'))
            ->assertOk()->assertDontSee('Motif confidentiel');
        $this->get(route('reclamations.show', $idB))->assertNotFound();
        $this->put(route('reclamations.statut', $idB), ['statut' => 'fermee'])->assertNotFound();
        $this->post(route('reclamations.echanges.store', $idB), [
            'date_echange' => '2026-10-29T15:00', 'type_echange' => 'note',
            'contenu' => 'Tentative interdite',
        ])->assertNotFound();
        $this->post(route('reclamations.store'), [
            'client_id' => $clientB, 'date_reclamation' => '2026-10-29', 'motif' => 'Hors société',
        ])->assertSessionHasErrors('client_id');
    }
}
