<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\StatistiquesPeriode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class StatistiquesPeriodeTest extends TestCase
{
    use RefreshDatabase;

    private function societe(string $code): int
    {
        return (int) DB::table('societes')->insertGetId(['code' => $code, 'nom' => 'Société '.$code]);
    }

    private function utilisateur(int $societeId, string $role = 'comptable'): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'nom' => 'Test statistiques',
            'email' => uniqid('stats_', true).'@example.test',
            'password_hash' => password_hash('TestFortitudeLong123!', PASSWORD_ARGON2ID),
            'acces_groupe' => 'aucun',
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $id, 'societe_id' => $societeId, 'role' => $role,
        ]);
        return User::findOrFail($id);
    }

    private function client(int $societeId): int
    {
        return (int) DB::table('clients')->insertGetId([
            'societe_id' => $societeId, 'code' => 'C-STAT', 'nom' => 'Client statistiques',
        ]);
    }

    public function test_periode_multiannee_exclut_rejets_et_reprises_et_reconcilie_semaines(): void
    {
        $a = $this->societe('ST09A');
        $client = $this->client($a);
        DB::table('factures')->insert([
            ['societe_id' => $a, 'client_id' => $client, 'numero' => 'ST-01',
                'date_facture' => '2025-12-31', 'montant_ht' => '100.00', 'tva' => '20.00', 'origine' => 'facture'],
            ['societe_id' => $a, 'client_id' => $client, 'numero' => 'REP-ST',
                'date_facture' => '2026-01-03', 'montant_ht' => '50.00', 'tva' => '0.00', 'origine' => 'reprise_solde'],
        ]);
        DB::table('encaissements')->insert([
            ['societe_id' => $a, 'date_encaissement' => '2025-12-30', 'montant' => '60.00',
                'statut' => 'credite', 'mode_paiement' => 'Virement'],
            ['societe_id' => $a, 'date_encaissement' => '2026-01-05', 'montant' => '40.00',
                'statut' => 'depose', 'mode_paiement' => 'Virement'],
            ['societe_id' => $a, 'date_encaissement' => '2026-01-07', 'montant' => '22.00',
                'statut' => 'rejete', 'mode_paiement' => 'Chèque'],
        ]);
        DB::table('avoirs')->insert([
            'societe_id' => $a, 'client_id' => $client, 'numero' => 'AV-ST-01',
            'date_avoir' => '2026-01-05', 'montant' => '10.00',
        ]);
        $r = app(StatistiquesPeriode::class)->calculer($a, '2025-12-28', '2026-01-10');
        $this->assertSame(['nombre' => 2, 'total' => '100.00'], $r['encaisse']);
        $this->assertSame(['nombre' => 1, 'total' => '22.00'], $r['rejete']);
        $this->assertSame(['nombre' => 1, 'total' => '120.00'], $r['facture']);
        $this->assertSame(['nombre' => 1, 'total' => '10.00'], $r['avoir']);
        $this->assertCount(3, $r['semaines']);
        $this->assertSame('202601', $r['semaines'][1]['cle']);
        $this->assertSame('100.00', $r['semaines'][2]['cumul_encaisse']);
        $this->assertSame('0.00', $r['controle']['ecart_encaisse']);
        $this->assertSame('0.00', $r['controle']['ecart_facture']);
        $this->assertSame('0.00', $r['controle']['ecart_avoir']);
        $this->assertSame(0, $r['controle']['ecart_nombre_encaisse']);
        $this->assertSame(0, $r['controle']['ecart_nombre_facture']);
        $this->assertSame(0, $r['controle']['ecart_nombre_avoir']);
        $this->assertSame('100.00', $r['modes'][0]['total']);
    }

    public function test_isolation_et_acces_lecture_autorise(): void
    {
        $a = $this->societe('ST09B');
        $b = $this->societe('ST09C');
        $clientB = $this->client($b);
        DB::table('factures')->insert([
            'societe_id' => $b, 'client_id' => $clientB, 'numero' => 'AUTRE-FAC',
            'date_facture' => '2026-05-10', 'montant_ht' => '99999.00', 'tva' => '0.00',
        ]);
        $this->actingAs($this->utilisateur($a, 'lecteur'))
            ->withSession(['societe_active_id' => $a]);
        $this->get(route('statistiques.periode', ['du' => '2026-05-01', 'au' => '2026-05-31']))
            ->assertOk()->assertSee('Statistiques par période')->assertDontSee('99 999 Ar');
        $r = app(StatistiquesPeriode::class)->calculer($a, '2026-05-01', '2026-05-31');
        $this->assertSame('0.00', $r['facture']['total']);
    }

    public function test_role_stock_refuse_et_periodedeplusde60semaines_invalide(): void
    {
        $a = $this->societe('ST09D');
        $this->actingAs($this->utilisateur($a, 'stock'))
            ->withSession(['societe_active_id' => $a]);
        $this->get(route('statistiques.periode'))->assertForbidden();
        $this->get(route('statistiques.periode', [
            'du' => '2025-01-01', 'au' => '2026-10-29',
        ]))->assertForbidden();
    }

    public function test_la_validation_bloque_plus_de_60_semaines_et_dates_inversees(): void
    {
        $a = $this->societe('ST09E');
        $this->actingAs($this->utilisateur($a))
            ->withSession(['societe_active_id' => $a]);
        $this->get(route('statistiques.periode', [
            'du' => '2025-01-01', 'au' => '2026-10-29',
        ]))->assertSessionHasErrors('au');
        $this->get(route('statistiques.periode', [
            'du' => '2026-05-02', 'au' => '2026-05-01',
        ]))->assertSessionHasErrors('au');
    }
}
