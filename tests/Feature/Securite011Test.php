<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A EXECUTER UNIQUEMENT SUR UNE BASE DE TEST SACRIFIABLE. */
final class Securite011Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        $base = $_ENV['DB_DATABASE'] ?? $_SERVER['DB_DATABASE'] ?? getenv('DB_DATABASE');
        if ($base !== 'fortitude_test') {
            throw new \LogicException('Refus de lancer des tests destructifs hors de fortitude_test.');
        }
        parent::setUp();
    }

    private function preparerUtilisateur(string $niveauGroupe): User
    {
        $societe = DB::table('societes')->insertGetId(['code' => 'SEC011', 'nom' => 'Test Sécurité']);
        $id = DB::table('users')->insertGetId([
            'nom' => 'Test', 'email' => 'sec011@example.test', 'password_hash' => password_hash('Fake123456789!', PASSWORD_ARGON2ID),
            'acces_groupe' => $niveauGroupe, 'actif' => 1,
        ]);
        DB::table('user_societes')->insert(['user_id' => $id, 'societe_id' => $societe, 'role' => 'direction']);
        return User::findOrFail($id);
    }

    public function test_mfa_est_obligatoire_pour_direction(): void
    {
        $user = $this->preparerUtilisateur('aucun');
        $this->actingAs($user)->withSession(['societe_active_id' => 1]);
        $this->get('/clients')->assertRedirect(route('mfa.configurer'));
    }

    public function test_lecture_groupe_ne_peut_pas_ecrire(): void
    {
        $user = $this->preparerUtilisateur('lecture');
        $this->actingAs($user)->withSession(['societe_active_id' => 1, 'fortitude_mfa_user_id' => $user->id]);
        $this->post('/clients', [])->assertForbidden();
        $this->post('/imports-financiers/confirmer', [])->assertForbidden();
    }

    public function test_deconnexion_reste_accessible_avant_mfa(): void
    {
        $user = $this->preparerUtilisateur('lecture');
        $this->actingAs($user)->post('/deconnexion')->assertRedirect(route('connexion'));
    }
}
