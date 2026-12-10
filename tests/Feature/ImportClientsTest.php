<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ImportClientsTest extends TestCase
{
    use RefreshDatabase;

    private function utilisateurDirection(int $societeId): User
    {
        $userId = DB::table('users')->insertGetId([
            'nom' => 'Direction test',
            'email' => 'direction-import@example.test',
            'password_hash' => password_hash('MotDePasseDeTest123!', PASSWORD_ARGON2ID),
            'actif' => 1,
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $userId,
            'societe_id' => $societeId,
            'role' => 'direction',
        ]);
        return User::findOrFail($userId);
    }

    public function test_import_csv_accepte_une_ligne_et_signale_un_doublon(): void
    {
        $societeId = DB::table('societes')->insertGetId(['code' => 'CSV001', 'nom' => 'Société CSV']);
        DB::table('clients')->insert(['societe_id' => $societeId, 'code' => 'EXISTE', 'nom' => 'Déjà présent']);
        $utilisateur = $this->utilisateurDirection($societeId);

        $contenu = "code;nom;agence_code;telephone;email;observations;actif\n".
            "NOUVEAU;Client fictif;;0340000000;contact@example.test;;1\n".
            "EXISTE;Doublon;;;;;1\n";

        $fichier = UploadedFile::fake()->createWithContent('clients.csv', $contenu);
        $this->actingAs($utilisateur)->withSession(['societe_active_id' => $societeId])
            ->post(route('clients.import.store'), ['fichier' => $fichier])
            ->assertOk()
            ->assertSee('1</strong> clients importés', false)
            ->assertSee('1</strong> enregistrements rejetés', false);

        $this->assertDatabaseHas('clients', ['societe_id' => $societeId, 'code' => 'NOUVEAU']);
        $this->assertSame(1, DB::table('clients')->where('societe_id', $societeId)->where('code', 'EXISTE')->count());
    }
}
