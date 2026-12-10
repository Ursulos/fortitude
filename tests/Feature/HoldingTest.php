<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\ConsolidationHolding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class HoldingTest extends TestCase
{
    use RefreshDatabase;

    private function societe(string $code, bool $actif = true): int
    {
        return (int) DB::table('societes')->insertGetId([
            'code' => $code, 'nom' => 'Société '.$code, 'actif' => $actif ? 1 : 0,
        ]);
    }

    private function utilisateur(string $acces = 'aucun'): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'nom' => 'Test Holding', 'email' => uniqid('holding_', true).'@example.test',
            'password_hash' => password_hash('TestFortitudeLong123!', PASSWORD_ARGON2ID),
            'acces_groupe' => $acces, 'actif' => 1,
        ]);
        return User::findOrFail($id);
    }

    private function client(int $societeId): int
    {
        return (int) DB::table('clients')->insertGetId([
            'societe_id' => $societeId, 'code' => 'TEST', 'nom' => 'Client Holding',
        ]);
    }

    public function test_un_directeur_societe_est_refuse_meme_avec_role_direction(): void
    {
        $a = $this->societe('H10A');
        $user = $this->utilisateur();
        DB::table('user_societes')->insert([
            'user_id' => $user->id, 'societe_id' => $a, 'role' => 'direction',
        ]);
        $this->actingAs($user)->withSession(['societe_active_id' => $a]);
        $this->get(route('holding.index'))->assertForbidden();
    }

    public function test_lecteur_groupe_peut_voir_le_groupe(): void
    {
        $a = $this->societe('H10B');
        $this->actingAs($this->utilisateur('lecture'))->withSession(['societe_active_id' => $a]);
        $this->get(route('holding.index', ['annee' => 2026]))
            ->assertOk()->assertSee('Vue Holding')->assertSee('Société H10B');
    }

    public function test_groupe_calcul_avec_deux_societes_et_exclusion_reprises_rejets(): void
    {
        $a = $this->societe('H10C');
        $b = $this->societe('H10D', false);
        $ca = $this->client($a);
        $cb = $this->client($b);
        DB::table('factures')->insert([
            ['societe_id' => $a, 'client_id' => $ca, 'numero' => 'FA-1', 'date_facture' => '2026-02-01', 'montant_ht' => '100.00', 'tva' => '20.00', 'origine' => 'facture'],
            ['societe_id' => $a, 'client_id' => $ca, 'numero' => 'FA-R', 'date_facture' => '2026-02-02', 'montant_ht' => '700.00', 'tva' => '0.00', 'origine' => 'reprise_solde'],
            ['societe_id' => $b, 'client_id' => $cb, 'numero' => 'FB-1', 'date_facture' => '2026-03-01', 'montant_ht' => '200.00', 'tva' => '40.00', 'origine' => 'facture'],
            ['societe_id' => $b, 'client_id' => $cb, 'numero' => 'FB-OLD', 'date_facture' => '2025-06-01', 'montant_ht' => '50.00', 'tva' => '10.00', 'origine' => 'facture'],
        ]);
        DB::table('encaissements')->insert([
            ['societe_id' => $a, 'date_encaissement' => '2026-04-01', 'montant' => '10.00', 'statut' => 'credite', 'numero_facture' => 'FA-1'],
            ['societe_id' => $b, 'date_encaissement' => '2026-04-02', 'montant' => '30.00', 'statut' => 'depose', 'numero_facture' => 'FB-1'],
            ['societe_id' => $b, 'date_encaissement' => '2026-04-03', 'montant' => '900.00', 'statut' => 'rejete', 'numero_facture' => 'FB-1'],
        ]);
        $r = app(ConsolidationHolding::class)->calculer($this->utilisateur('complet'), 2026);
        $this->assertSame(2, $r['nombre_societes']);
        $this->assertSame(1, $r['nombre_actives']);
        $this->assertSame('360.00', $r['total']['annuel'][2026]['facture_ttc']);
        $this->assertSame('40.00', $r['total']['annuel'][2026]['encaisse']);
        $this->assertSame('60.00', $r['total']['annuel'][2025]['facture_ttc']);
        $this->assertSame('0.00', $r['total']['controle_du']);
        $this->assertFalse($r['societes'][0]['actif'] && $r['societes'][1]['actif']);
        $this->assertSame('360.00', (string) \Brick\Math\BigDecimal::of($r['total']['annuel'][2026]['facture_net'])
            ->plus($r['total']['annuel'][2026]['avoirs_imputes'])->toScale(2));
    }

    public function test_filtre_annee_invalide_et_utilisateur_inactif_refuses(): void
    {
        $u = $this->utilisateur('complet');
        $this->actingAs($u);
        // La route échoue en validation avant toute lecture de consolidation.
        $this->get(route('holding.index', ['annee' => 1800]))->assertSessionHasErrors('annee');
        DB::table('users')->where('id', $u->id)->update(['actif' => 0]);
        $this->get(route('holding.index'))->assertForbidden();
    }

    public function test_service_refuse_acces_societe_meme_si_appel_direct(): void
    {
        $this->expectException(\Illuminate\Auth\Access\AuthorizationException::class);
        app(ConsolidationHolding::class)->calculer($this->utilisateur('aucun'), 2026);
    }
}
