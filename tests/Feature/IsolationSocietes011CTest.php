<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Facture;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/**
 * Lot 011-C : base fortitude_test UNIQUEMENT.
 * Sans RefreshDatabase : aucune table n'est supprimée ou recréée.
 * Chaque scénario travaille dans une transaction annulée en tearDown().
 */
final class IsolationSocietes011CTest extends TestCase
{
    private bool $transactionOuverte = false;

    protected function setUp(): void
    {
        parent::setUp();
        // IMPORTANT : vérifier les valeurs EFFECTIVES, après bootstrap Laravel,
        // avant de créer une transaction ou d'écrire la moindre donnée.
        $configuration = config('database.connections.mysql');
        if (config('app.env') !== 'testing'
            || config('database.default') !== 'mysql'
            || ! is_array($configuration)
            || (string) ($configuration['database'] ?? '') !== 'fortitude_test'
            || (string) ($configuration['username'] ?? '') !== 'fortitude_test_user'
            || ! in_array((string) ($configuration['host'] ?? ''), ['127.0.0.1', 'localhost'], true)
            || (string) ($configuration['port'] ?? '') !== '3307') {
            throw new LogicException('TEST BLOQUÉ : configuration MySQL de test non conforme.');
        }

        $resultat = DB::connection('mysql')->selectOne(
            'SELECT DATABASE() AS base_courante, CURRENT_USER() AS utilisateur_courant'
        );
        if ((string) ($resultat->base_courante ?? '') !== 'fortitude_test'
            || ! str_starts_with((string) ($resultat->utilisateur_courant ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('TEST BLOQUÉ : connexion MySQL réelle non conforme.');
        }
        foreach (['societes', 'users', 'user_societes', 'clients', 'factures',
            'audit_log', 'user_mfa_credentials', 'security_events'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                throw new LogicException('TEST BLOQUÉ : migration manquante pour '.$table);
            }
        }
        DB::connection('mysql')->beginTransaction();
        $this->transactionOuverte = true;
    }

    protected function tearDown(): void
    {
        try {
            if ($this->transactionOuverte) {
                $connexion = DB::connection('mysql');
                while ($connexion->transactionLevel() > 0) {
                    $connexion->rollBack();
                }
            }
        } finally {
            $this->transactionOuverte = false;
            parent::tearDown();
        }
    }

    /** @return array{societeA:int,societeB:int,clientA:int,clientB:int,factureB:int,userA:User} */
    private function preparerDeuxSocietes(): array
    {
        $societeA = (int) DB::table('societes')->insertGetId([
            'code' => 'Q011CA', 'nom' => 'Société de test A', 'actif' => 1,
        ]);
        $societeB = (int) DB::table('societes')->insertGetId([
            'code' => 'Q011CB', 'nom' => 'Société de test B', 'actif' => 1,
        ]);
        $userId = (int) DB::table('users')->insertGetId([
            'nom' => 'Direction locale de test',
            'email' => 'direction-011c@example.test',
            'password_hash' => password_hash('MotDePasseTest011C!2026', PASSWORD_ARGON2ID),
            'acces_groupe' => 'aucun', 'actif' => 1,
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $userId, 'societe_id' => $societeA, 'role' => 'direction',
        ]);
        $clientA = (int) DB::table('clients')->insertGetId([
            'societe_id' => $societeA, 'code' => 'QA011', 'nom' => 'Client de la société A',
        ]);
        $clientB = (int) DB::table('clients')->insertGetId([
            'societe_id' => $societeB, 'code' => 'QB011', 'nom' => 'Client secret de la société B',
        ]);
        $factureB = (int) DB::table('factures')->insertGetId([
            'societe_id' => $societeB, 'numero' => 'Q-B-011-C',
            'date_facture' => '2026-10-01', 'client_id' => $clientB,
            'montant_ht' => '100000.00', 'tva' => '20000.00',
            'origine' => 'facture',
        ]);
        return [
            'societeA' => $societeA, 'societeB' => $societeB,
            'clientA' => $clientA, 'clientB' => $clientB,
            'factureB' => $factureB,
            'userA' => User::query()->findOrFail($userId),
        ];
    }

    private function connecter(User $user, int $societeId): void
    {
        // La session MFA est simulée seulement dans cette base fictive,
        // pour tester les autorisations métier APRÈS l'authentification.
        $this->actingAs($user)->withSession([
            'societe_active_id' => $societeId,
            'fortitude_mfa_user_id' => $user->id,
        ]);
    }

    public function test_scope_eloquent_limite_les_clients_a_la_societe_active(): void
    {
        $jeu = $this->preparerDeuxSocietes();
        $this->connecter($jeu['userA'], $jeu['societeA']);
        self::assertSame(1, Client::query()->count());
        self::assertSame('Client de la société A', Client::query()->firstOrFail()->nom);
    }

    public function test_liste_clients_ne_revele_pas_un_client_etranger(): void
    {
        $jeu = $this->preparerDeuxSocietes();
        $this->connecter($jeu['userA'], $jeu['societeA']);
        $this->get('/clients')->assertOk()
            ->assertSee('Client de la société A')
            ->assertDontSee('Client secret de la société B');
    }

    public function test_lien_direct_vers_client_etranger_est_introuvable(): void
    {
        $jeu = $this->preparerDeuxSocietes();
        $this->connecter($jeu['userA'], $jeu['societeA']);
        $this->get('/clients/'.$jeu['clientB'])->assertNotFound();
        $this->put('/clients/'.$jeu['clientB'], [
            'code' => 'QB011', 'nom' => 'Tentative de modification',
        ])->assertNotFound();
        self::assertSame('Client secret de la société B',
            DB::table('clients')->where('id', $jeu['clientB'])->value('nom'));
    }

    public function test_lien_direct_vers_facture_etrangere_est_introuvable(): void
    {
        $jeu = $this->preparerDeuxSocietes();
        $this->connecter($jeu['userA'], $jeu['societeA']);
        $this->get('/factures/'.$jeu['factureB'])->assertNotFound();
        self::assertSame(0, Facture::query()->where('societe_id', $jeu['societeB'])->count());
    }

    public function test_creation_facture_avec_client_etranger_est_rejetee(): void
    {
        $jeu = $this->preparerDeuxSocietes();
        $this->connecter($jeu['userA'], $jeu['societeA']);
        $this->post('/factures', [
            'numero' => 'Q-A-TEST-FRAUDE', 'date_facture' => '2026-10-01',
            'client_id' => $jeu['clientB'], 'montant_ht' => '50000.00',
            'origine' => 'facture',
        ])->assertSessionHasErrors('client_id');
        self::assertFalse(DB::table('factures')->where('numero', 'Q-A-TEST-FRAUDE')->exists());
    }

    public function test_direction_locale_ne_peut_pas_activer_une_societe_etrangere(): void
    {
        $jeu = $this->preparerDeuxSocietes();
        $this->connecter($jeu['userA'], $jeu['societeA']);
        $this->post('/societe', ['societe_id' => $jeu['societeB']])->assertForbidden();
    }

    public function test_lecture_groupe_ne_peut_pas_creer_client_ni_facture(): void
    {
        $jeu = $this->preparerDeuxSocietes();
        DB::table('users')->where('id', $jeu['userA']->id)
            ->update(['acces_groupe' => 'lecture']);
        $jeu['userA']->refresh();
        $this->connecter($jeu['userA'], $jeu['societeA']);
        $this->post('/clients', [
            'code' => 'BLOQ011C', 'nom' => 'Modification interdite',
        ])->assertForbidden();
        $this->post('/factures', [
            'numero' => 'BLOQ-F-011C', 'date_facture' => '2026-10-01',
            'client_id' => $jeu['clientA'], 'montant_ht' => '1.00',
            'origine' => 'facture',
        ])->assertForbidden();
        self::assertFalse(DB::table('clients')->where('code', 'BLOQ011C')->exists());
        self::assertFalse(DB::table('factures')->where('numero', 'BLOQ-F-011C')->exists());
    }
}
