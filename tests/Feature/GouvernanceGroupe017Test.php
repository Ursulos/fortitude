<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

final class GouvernanceGroupe017Test extends TestCase
{
    private bool $transactionOuverte = false;
    private int $societeA;
    private int $societeB;
    private User $administrateur;
    private User $directionLocale;
    private User $autre;

    protected function setUp(): void
    {
        parent::setUp();
        $config = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || !is_array($config) || ($config['database'] ?? '') !== 'fortitude_test'
            || ($config['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($config['port'] ?? '') !== '3307'
            || !in_array($config['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            throw new LogicException('ARRÊT : tests 017 réservés à fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || !str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : connexion MySQL de test non reconnue.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'factures', 'clients',
            'devis', 'proformas', 'tickets_services', 'contrats_clients'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new LogicException('Table manquante pour les tests 017 : '.$table);
            }
        }
        DB::beginTransaction();
        $this->transactionOuverte = true;
        $this->societeA = (int) DB::table('societes')->insertGetId([
            'code' => 'T017A', 'nom' => 'Société A', 'actif' => 1,
        ]);
        $this->societeB = (int) DB::table('societes')->insertGetId([
            'code' => 'T017B', 'nom' => 'Société B', 'actif' => 1,
        ]);
        $this->administrateur = $this->utilisateur('admin017', 'complet');
        $this->directionLocale = $this->utilisateur('local017', 'aucun');
        $this->autre = $this->utilisateur('autre017', 'aucun');
        DB::table('user_societes')->insert([
            'user_id' => $this->directionLocale->id, 'societe_id' => $this->societeA,
            'role' => 'direction',
        ]);
    }

    private function utilisateur(string $nom, string $groupe): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'nom' => $nom, 'email' => $nom.'@example.test',
            'password_hash' => password_hash('TestFortitude!017', PASSWORD_ARGON2ID),
            'acces_groupe' => $groupe, 'actif' => 1,
        ]);
        return User::query()->findOrFail($id);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->transactionOuverte) {
                while (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
            }
        } finally {
            $this->transactionOuverte = false;
            parent::tearDown();
        }
    }

    private function connecter(User $user): void
    {
        $this->actingAs($user)->withSession([
            'societe_active_id' => $this->societeA,
            'fortitude_mfa_user_id' => $user->id,
        ]);
    }

    public function test_direction_groupe_voit_inventaire_des_deux_societes(): void
    {
        $this->connecter($this->administrateur);
        $this->get('/groupe/gouvernance')->assertOk()->assertSee('T017A')->assertSee('T017B');
    }

    public function test_lecture_groupe_voit_inventaire_sans_habilitations_nominatives(): void
    {
        $lecteur = $this->utilisateur('lecteur017', 'lecture');
        $this->connecter($lecteur);
        $this->get('/groupe/gouvernance')->assertOk()->assertDontSee('local017');
    }

    public function test_direction_locale_ne_peut_pas_ouvrir_gouvernance(): void
    {
        $this->connecter($this->directionLocale);
        $this->get('/groupe/gouvernance')->assertForbidden();
    }

    public function test_lecture_groupe_ne_peut_pas_creer_de_societe(): void
    {
        $lecteur = $this->utilisateur('lecteur017', 'lecture');
        $this->connecter($lecteur);
        $this->post('/groupe/societes', [
            'code' => 'INTRUS', 'nom' => 'Tentative', 'confirmation_inactive' => '1',
        ])->assertForbidden();
        self::assertFalse(DB::table('societes')->where('code', 'INTRUS')->exists());
    }

    public function test_groupe_complet_cree_une_societe_inactive_avec_audit(): void
    {
        $this->connecter($this->administrateur);
        $this->post('/groupe/societes', [
            'code' => 'nouvelle017', 'nom' => 'Nouvelle société', 'confirmation_inactive' => '1',
        ])->assertRedirect();
        $societe = DB::table('societes')->where('code', 'NOUVELLE017')->first();
        self::assertNotNull($societe);
        self::assertSame(0, (int) $societe->actif);
        self::assertSame('MGA', $societe->devise);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'societes')
            ->where('row_id', $societe->id)->where('action', 'create')->count());
    }

    public function test_confirmation_inactive_obligatoire(): void
    {
        $this->connecter($this->administrateur);
        $this->post('/groupe/societes', ['code' => 'N017', 'nom' => 'Sans validation'])
            ->assertSessionHasErrors('confirmation_inactive');
    }

    public function test_code_societe_duplique_refuse(): void
    {
        $this->connecter($this->administrateur);
        $this->post('/groupe/societes', [
            'code' => 'T017A', 'nom' => 'Doublon', 'confirmation_inactive' => '1',
        ])->assertSessionHasErrors('code');
    }

    public function test_groupe_complet_attribue_un_role_local_avec_audit(): void
    {
        $this->connecter($this->administrateur);
        $this->post('/groupe/habilitations', [
            'societe_id' => $this->societeB, 'user_id' => $this->autre->id, 'role' => 'comptable',
        ])->assertRedirect();
        self::assertTrue(DB::table('user_societes')->where('societe_id', $this->societeB)
            ->where('user_id', $this->autre->id)->where('role', 'comptable')->exists());
        self::assertSame('aucun', DB::table('users')->where('id', $this->autre->id)->value('acces_groupe'));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'user_societes')
            ->where('action', 'create')->where('societe_id', $this->societeB)->count());
    }

    public function test_groupe_lecture_ne_peut_attribuer_un_role(): void
    {
        $lecteur = $this->utilisateur('lecteur017', 'lecture');
        $this->connecter($lecteur);
        $this->post('/groupe/habilitations', [
            'societe_id' => $this->societeB, 'user_id' => $this->autre->id, 'role' => 'direction',
        ])->assertForbidden();
    }

    public function test_role_groupe_injecte_dans_requete_refuse(): void
    {
        $this->connecter($this->administrateur);
        $this->post('/groupe/habilitations', [
            'societe_id' => $this->societeB, 'user_id' => $this->autre->id, 'role' => 'complet',
        ])->assertSessionHasErrors('role');
        self::assertSame('aucun', DB::table('users')->where('id', $this->autre->id)->value('acces_groupe'));
    }

    public function test_revoquer_un_role_local_est_audite(): void
    {
        DB::table('user_societes')->insert([
            'societe_id' => $this->societeB, 'user_id' => $this->autre->id, 'role' => 'stock',
        ]);
        $this->connecter($this->administrateur);
        $this->delete('/groupe/habilitations', [
            'societe_id' => $this->societeB, 'user_id' => $this->autre->id, 'role' => 'stock',
        ])->assertRedirect();
        self::assertFalse(DB::table('user_societes')->where('societe_id', $this->societeB)
            ->where('user_id', $this->autre->id)->where('role', 'stock')->exists());
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'user_societes')
            ->where('action', 'delete')->where('societe_id', $this->societeB)->count());
    }

    public function test_ne_peut_revoquer_dernier_directeur_actif(): void
    {
        $this->connecter($this->administrateur);
        $this->delete('/groupe/habilitations', [
            'societe_id' => $this->societeA, 'user_id' => $this->directionLocale->id,
            'role' => 'direction',
        ])->assertSessionHasErrors('role');
        self::assertTrue(DB::table('user_societes')->where('societe_id', $this->societeA)
            ->where('user_id', $this->directionLocale->id)->where('role', 'direction')->exists());
    }

    public function test_attribution_ne_modifie_pas_les_donnees_financieres(): void
    {
        $this->connecter($this->administrateur);
        $this->post('/groupe/habilitations', [
            'societe_id' => $this->societeB, 'user_id' => $this->autre->id, 'role' => 'lecteur',
        ])->assertRedirect();
        self::assertSame(0, DB::table('factures')->whereIn('societe_id', [$this->societeA, $this->societeB])->count());
        self::assertSame(0, DB::table('devis')->whereIn('societe_id', [$this->societeA, $this->societeB])->count());
        self::assertSame(0, DB::table('proformas')->whereIn('societe_id', [$this->societeA, $this->societeB])->count());
    }
}
