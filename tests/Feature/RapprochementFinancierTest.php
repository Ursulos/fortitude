<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\RapprochementFinancier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class RapprochementFinancierTest extends TestCase
{
    use RefreshDatabase;

    private function societe(string $code): int
    {
        return (int) DB::table('societes')->insertGetId([
            'code' => $code, 'nom' => 'Société '.$code,
        ]);
    }

    private function client(int $societeId): int
    {
        return (int) DB::table('clients')->insertGetId([
            'societe_id' => $societeId, 'code' => 'C001', 'nom' => 'Client de test',
        ]);
    }

    private function utilisateur(int $societeId, string $role = 'comptable'): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'nom' => 'Test '.$role, 'email' => uniqid('rapp_', true).'@example.test',
            'password_hash' => password_hash('TestOnly12345!', PASSWORD_ARGON2ID),
            'acces_groupe' => 'aucun',
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $id, 'societe_id' => $societeId, 'role' => $role,
        ]);
        return User::findOrFail($id);
    }

    public function test_les_chiffres_excluent_les_reprises_et_les_rejets(): void
    {
        $a = $this->societe('RA01');
        $client = $this->client($a);
        DB::table('factures')->insert([
            ['societe_id' => $a, 'client_id' => $client, 'numero' => 'INV-01',
                'date_facture' => '2026-10-15', 'montant_ht' => '100.00', 'tva' => '20.00',
                'origine' => 'facture'],
            ['societe_id' => $a, 'client_id' => $client, 'numero' => 'REP-01',
                'date_facture' => '2026-10-15', 'montant_ht' => '50.00', 'tva' => '0.00',
                'origine' => 'reprise_solde'],
        ]);
        DB::table('encaissements')->insert([
            ['societe_id' => $a, 'numero_facture' => 'INV-01', 'date_encaissement' => '2026-10-16',
                'montant' => '40.00', 'statut' => 'credite'],
            ['societe_id' => $a, 'numero_facture' => 'INV-01', 'date_encaissement' => '2026-10-16',
                'montant' => '10.00', 'statut' => 'rejete'],
        ]);
        $service = app(RapprochementFinancier::class);
        $annuel = $service->totauxAnnuels($a, 2026);
        $this->assertSame(1, $annuel['nombre_factures']);
        $this->assertSame('120.00', $annuel['facture_ttc']);
        $this->assertSame('40.00', $annuel['encaisse_annee']);
        $this->assertSame('40.00', $annuel['encaisse_sur_factures']);
        $this->assertSame('50.00', $annuel['reprises_ttc']);
    }

    public function test_situation_et_controle_sur_un_cas_simple(): void
    {
        $a = $this->societe('RA02');
        $client = $this->client($a);
        DB::table('factures')->insert([
            'societe_id' => $a, 'client_id' => $client, 'numero' => 'INV-02',
            'date_facture' => '2020-01-01', 'montant_ht' => '90.00', 'tva' => '0.00',
        ]);
        $situation = app(RapprochementFinancier::class)->situation($a);
        $this->assertSame('90.00', $situation['echu']);
        $this->assertSame('90.00', $situation['total_du']);
        $this->assertSame('0.00', $situation['ecart_total']);
        $this->assertSame('0.00', $situation['ecart_tranches']);
    }

    public function test_comparaison_decimal_exact_sans_float(): void
    {
        $service = app(RapprochementFinancier::class);
        $comparaison = $service->comparer(['facture_ttc' => '100.01'], ['facture_ttc' => '100.02']);
        $this->assertSame('0.01', $comparaison['facture_ttc']['ecart']);
    }

    public function test_isolation_par_societe_et_permissions(): void
    {
        $a = $this->societe('RA03');
        $b = $this->societe('RA04');
        $clientB = $this->client($b);
        DB::table('factures')->insert([
            'societe_id' => $b, 'client_id' => $clientB, 'numero' => 'SECRET-01',
            'date_facture' => '2026-05-01', 'montant_ht' => '5000.00', 'tva' => '0.00',
        ]);
        $this->actingAs($this->utilisateur($a))
            ->withSession(['societe_active_id' => $a]);
        $this->get(route('rapprochement.index', ['annee' => 2026]))
            ->assertOk()->assertSee('0 Ar')->assertDontSee('5 000 Ar');
        $this->assertSame('0.00', app(RapprochementFinancier::class)->totauxAnnuels($a, 2026)['facture_ttc']);
    }

    public function test_profil_stock_ne_peut_pas_lire_le_rapprochement(): void
    {
        $a = $this->societe('RA05');
        $this->actingAs($this->utilisateur($a, 'stock'))
            ->withSession(['societe_active_id' => $a]);
        $this->get(route('rapprochement.index'))->assertForbidden();
        $this->post(route('rapprochement.comparer'), ['annee' => 2026, 'facture_ttc' => '100.00'])
            ->assertForbidden();
    }

    public function test_un_encaissement_sans_facture_est_signale_et_ne_change_pas_les_autres_societes(): void
    {
        $a = $this->societe('RA06');
        $b = $this->societe('RA07');
        $client = $this->client($b);
        DB::table('factures')->insert([
            'societe_id' => $b, 'client_id' => $client, 'numero' => 'SAME-01',
            'date_facture' => '2026-10-15', 'montant_ht' => '10.00', 'tva' => '0.00',
        ]);
        DB::table('encaissements')->insert([
            'societe_id' => $a, 'numero_facture' => 'SAME-01',
            'date_encaissement' => '2026-10-16', 'montant' => '10.00', 'statut' => 'depose',
        ]);
        $anomalies = app(RapprochementFinancier::class)->anomalies($a);
        $this->assertSame(1, $anomalies['encaissements_sans_facture']);
    }
}
