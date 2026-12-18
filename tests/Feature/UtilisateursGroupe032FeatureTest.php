<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\InstallationGroupe032;
use App\Support\CatalogueGroupe032;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\Concerns\CompteurSocietes024;
use Tests\TestCase;

final class UtilisateursGroupe032FeatureTest extends TestCase
{
    private bool $transactionOuverte = false;
    private int $societe;
    private User $admin;
    private User $directionLocale;
    private User $lecteurGroupe;

    protected function setUp(): void
    {
        parent::setUp();
        $config = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || ! is_array($config) || ($config['database'] ?? '') !== 'fortitude_test'
            || ($config['username'] ?? '') !== 'fortitude_test_user' || (string) ($config['port'] ?? '') !== '3307'
            || ! in_array($config['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            throw new LogicException('ARRÊT : tests 032 réservés à fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test' || ! str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : connexion MySQL de test non reconnue.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'security_events'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException('Table manquante pour les tests 032 : '.$table);
            }
        }
        if (! Schema::hasColumn('users', 'doit_changer_mot_de_passe')) {
            throw new LogicException('Migration 032 non appliquée sur fortitude_test (php artisan migrate --env=testing).');
        }
        DB::beginTransaction();
        $this->transactionOuverte = true;
        $this->societe = (int) DB::table('societes')->insertGetId(['id' => 232, 'code' => 'T032A', 'nom' => 'Société test 032', 'actif' => 1]);
        $this->admin = $this->utilisateur('admin032', 'complet');
        $this->directionLocale = $this->utilisateur('local032', 'aucun');
        $this->lecteurGroupe = $this->utilisateur('lecteurgroupe032', 'lecture');
        DB::table('user_societes')->insert(['user_id' => $this->directionLocale->id, 'societe_id' => $this->societe, 'role' => 'direction']);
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
            CompteurSocietes024::restaurer();
            parent::tearDown();
        }
    }

    private function utilisateur(string $nom, string $groupe, bool $temporaire = false): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'nom' => $nom, 'email' => $nom.'@example.test', 'password_hash' => Hash::make('MotDePasseTest032'),
            'acces_groupe' => $groupe, 'actif' => 1, 'doit_changer_mot_de_passe' => $temporaire ? 1 : 0,
        ]);

        return User::query()->findOrFail($id);
    }

    private function connecter(User $user): void
    {
        $this->actingAs($user)->withSession(['societe_active_id' => $this->societe, 'fortitude_mfa_user_id' => $user->id]);
    }

    public function test_installation_cree_les_societes_manquantes_sans_toucher_aux_existantes(): void
    {
        DB::table('societes')->updateOrInsert(['code' => 'AEGIS24'], ['nom' => 'Aegis personnalisée', 'couleur' => '#111111', 'actif' => 1]);
        $premier = (new InstallationGroupe032())->installer();
        self::assertContains('AEGIS24', $premier['existantes']);
        $aegis = DB::table('societes')->where('code', 'AEGIS24')->first();
        self::assertSame('#111111', $aegis->couleur);
        self::assertSame('Aegis personnalisée', $aegis->nom);
        foreach (array_keys(CatalogueGroupe032::SOCIETES) as $code) {
            self::assertTrue(DB::table('societes')->where('code', $code)->exists(), $code);
        }
        $second = (new InstallationGroupe032())->installer();
        self::assertSame([], $second['crees']);
        self::assertCount(6, $second['existantes']);
    }

    public function test_commande_installer_est_idempotente(): void
    {
        $this->artisan('fortitude:groupe-installer')->assertSuccessful();
        $this->artisan('fortitude:groupe-installer')->expectsOutputToContain('0 société(s) créée(s), 6 déjà présente(s).')->assertSuccessful();
    }

    public function test_seule_la_direction_groupe_complet_voit_et_cree_des_comptes(): void
    {
        foreach ([$this->directionLocale, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus);
            $this->get('/groupe/utilisateurs')->assertForbidden();
            $this->post('/groupe/utilisateurs', ['nom' => 'Intrus', 'email' => 'intrus032@example.test'])->assertForbidden();
        }
        self::assertFalse(DB::table('users')->where('email', 'intrus032@example.test')->exists());
    }

    public function test_creation_genere_un_mot_de_passe_temporaire_audite_sans_secret(): void
    {
        $this->connecter($this->admin);
        $this->post('/groupe/utilisateurs', [
            'nom' => 'Nouvelle Personne', 'email' => 'Nouvelle032@Example.test',
            'societe_appartenance_id' => $this->societe, 'societe_id' => $this->societe, 'role' => 'lecteur',
        ])->assertRedirect(route('groupe032.utilisateurs'))->assertSessionHas('mot_de_passe_temporaire');
        $temp = session('mot_de_passe_temporaire');
        $ligne = DB::table('users')->where('email', 'nouvelle032@example.test')->first();
        self::assertNotNull($ligne);
        self::assertSame('aucun', $ligne->acces_groupe);
        self::assertSame(1, (int) $ligne->doit_changer_mot_de_passe);
        self::assertTrue(Hash::check($temp['mot_de_passe'], $ligne->password_hash));
        self::assertGreaterThanOrEqual(12, strlen($temp['mot_de_passe']));
        self::assertTrue(DB::table('user_societes')->where(['user_id' => $ligne->id, 'societe_id' => $this->societe, 'role' => 'lecteur'])->exists());
        $audit = DB::table('audit_log')->where('table_name', 'users')->where('row_id', $ligne->id)->get();
        self::assertCount(1, $audit);
        self::assertStringNotContainsString($temp['mot_de_passe'], (string) $audit->first()->apres);
        self::assertStringNotContainsString('password', (string) $audit->first()->apres);
        self::assertTrue(DB::table('security_events')->where('event_type', 'utilisateur.cree')->exists());
    }

    public function test_email_deja_utilise_refuse(): void
    {
        $this->connecter($this->admin);
        $this->post('/groupe/utilisateurs', ['nom' => 'Doublon', 'email' => 'local032@example.test'])->assertSessionHasErrors('email');
    }

    public function test_role_sans_societe_refuse(): void
    {
        $this->connecter($this->admin);
        $this->post('/groupe/utilisateurs', ['nom' => 'Incomplet', 'email' => 'incomplet032@example.test', 'role' => 'direction'])->assertSessionHasErrors('societe_id');
        self::assertFalse(DB::table('users')->where('email', 'incomplet032@example.test')->exists());
    }

    public function test_desactivation_protegee_et_effective(): void
    {
        $this->connecter($this->admin);
        $this->post("/groupe/utilisateurs/{$this->admin->id}/etat", ['actif' => 0])->assertSessionHasErrors('etat');
        self::assertSame(1, (int) DB::table('users')->where('id', $this->admin->id)->value('actif'));

        $this->post("/groupe/utilisateurs/{$this->directionLocale->id}/etat", ['actif' => 0])->assertRedirect();
        self::assertSame(0, (int) DB::table('users')->where('id', $this->directionLocale->id)->value('actif'));
        $this->post("/groupe/utilisateurs/{$this->directionLocale->id}/etat", ['actif' => 1])->assertRedirect();
        self::assertSame(1, (int) DB::table('users')->where('id', $this->directionLocale->id)->value('actif'));
    }

    public function test_dernier_acces_groupe_complet_ne_peut_pas_etre_desactive(): void
    {
        $autre = $this->utilisateur('autreadmin032', 'complet');
        DB::table('users')->where('acces_groupe', 'complet')->whereNotIn('id', [$this->admin->id, $autre->id])->update(['actif' => 0]);
        $this->connecter($this->admin);
        $this->post("/groupe/utilisateurs/{$autre->id}/etat", ['actif' => 0])->assertRedirect();
        $this->connecter($autre);
        $this->post("/groupe/utilisateurs/{$this->admin->id}/etat", ['actif' => 0])->assertSessionHasErrors('etat');
    }

    public function test_reinitialisation_impose_un_nouveau_mot_de_passe(): void
    {
        $this->connecter($this->admin);
        $avant = (string) DB::table('users')->where('id', $this->directionLocale->id)->value('password_hash');
        $this->post("/groupe/utilisateurs/{$this->directionLocale->id}/reinitialiser")->assertRedirect()->assertSessionHas('mot_de_passe_temporaire');
        $ligne = DB::table('users')->where('id', $this->directionLocale->id)->first();
        self::assertNotSame($avant, $ligne->password_hash);
        self::assertSame(1, (int) $ligne->doit_changer_mot_de_passe);
        self::assertTrue(Hash::check(session('mot_de_passe_temporaire')['mot_de_passe'], $ligne->password_hash));
        $this->post("/groupe/utilisateurs/{$this->admin->id}/reinitialiser")->assertSessionHasErrors('etat');
    }

    public function test_compte_a_mot_de_passe_temporaire_est_redirige_puis_libere(): void
    {
        $temp = $this->utilisateur('temp032', 'aucun', true);
        DB::table('user_societes')->insert(['user_id' => $temp->id, 'societe_id' => $this->societe, 'role' => 'lecteur']);
        $this->connecter($temp);
        $this->get('/')->assertRedirect(route('compte032.mot-de-passe'));
        $this->get('/compte/mot-de-passe')->assertOk()->assertSee('temporaire');

        $this->put('/compte/mot-de-passe', ['mot_de_passe_actuel' => 'faux', 'mot_de_passe' => 'NouveauSolide2026', 'mot_de_passe_confirmation' => 'NouveauSolide2026'])
            ->assertSessionHasErrors('mot_de_passe_actuel');
        $this->put('/compte/mot-de-passe', ['mot_de_passe_actuel' => 'MotDePasseTest032', 'mot_de_passe' => 'court1', 'mot_de_passe_confirmation' => 'court1'])
            ->assertSessionHasErrors('mot_de_passe');
        $this->put('/compte/mot-de-passe', ['mot_de_passe_actuel' => 'MotDePasseTest032', 'mot_de_passe' => 'MotDePasseTest032', 'mot_de_passe_confirmation' => 'MotDePasseTest032'])
            ->assertSessionHasErrors('mot_de_passe');
        self::assertSame(1, (int) DB::table('users')->where('id', $temp->id)->value('doit_changer_mot_de_passe'));

        $this->put('/compte/mot-de-passe', ['mot_de_passe_actuel' => 'MotDePasseTest032', 'mot_de_passe' => 'NouveauSolide2026', 'mot_de_passe_confirmation' => 'NouveauSolide2026'])
            ->assertRedirect(route('tableau-de-bord'));
        $ligne = DB::table('users')->where('id', $temp->id)->first();
        self::assertSame(0, (int) $ligne->doit_changer_mot_de_passe);
        self::assertTrue(Hash::check('NouveauSolide2026', $ligne->password_hash));
        $this->actingAs(User::query()->findOrFail($temp->id))->get('/')->assertOk();
    }

    public function test_compte_lecture_groupe_peut_changer_son_mot_de_passe(): void
    {
        $this->connecter($this->lecteurGroupe);
        $this->put('/compte/mot-de-passe', ['mot_de_passe_actuel' => 'MotDePasseTest032', 'mot_de_passe' => 'AutreSolide2026x', 'mot_de_passe_confirmation' => 'AutreSolide2026x'])
            ->assertRedirect(route('tableau-de-bord'));
    }

    public function test_commande_cree_un_acces_groupe_complet_avec_mot_de_passe_genere(): void
    {
        $this->artisan('fortitude:utilisateur-creer', ['email' => 'Holding032@example.test', 'nom' => 'Direction Holding', '--groupe' => 'complet', '--genere' => true])
            ->expectsOutputToContain('Compte créé : holding032@example.test')->assertSuccessful();
        $ligne = DB::table('users')->where('email', 'holding032@example.test')->first();
        self::assertSame('complet', $ligne->acces_groupe);
        self::assertSame(1, (int) $ligne->doit_changer_mot_de_passe);
    }

    public function test_commande_refuse_mot_de_passe_faible_et_groupe_inconnu(): void
    {
        $this->artisan('fortitude:utilisateur-creer', ['email' => 'faible032@example.test', 'nom' => 'Faible', '--groupe' => 'superadmin', '--genere' => true])->assertFailed();
        self::assertFalse(DB::table('users')->where('email', 'faible032@example.test')->exists());
    }

    public function test_commande_attribue_un_role_local(): void
    {
        $this->artisan('fortitude:utilisateur-creer', ['email' => 'role032@example.test', 'nom' => 'Rôle', '--societe' => 'T032A', '--role' => 'comptable', '--genere' => true])->assertSuccessful();
        $id = (int) DB::table('users')->where('email', 'role032@example.test')->value('id');
        self::assertTrue(DB::table('user_societes')->where(['user_id' => $id, 'societe_id' => $this->societe, 'role' => 'comptable'])->exists());
    }

    public function test_la_page_des_utilisateurs_s_affiche_et_montre_le_mot_de_passe_temporaire_une_seule_fois(): void
    {
        $this->connecter($this->admin);
        $this->get('/groupe/utilisateurs')->assertOk()->assertSee('admin032@example.test')->assertSee('Créer un compte')->assertSee('Utilisateurs');
        $reponse = $this->followingRedirects()->post('/groupe/utilisateurs', ['nom' => 'Affichage', 'email' => 'affichage032@example.test']);
        $reponse->assertOk()->assertSee('Mot de passe temporaire')->assertSee('affichage032@example.test');
        $this->get('/groupe/utilisateurs')->assertOk()->assertDontSee('Mot de passe temporaire');
    }

    public function test_le_menu_propose_le_lien_mot_de_passe_a_tout_utilisateur_connecte(): void
    {
        $this->connecter($this->directionLocale);
        $this->get('/compte/mot-de-passe')->assertOk()->assertSee('Mon mot de passe');
        $this->get('/')->assertOk()->assertSee('Mon mot de passe')->assertDontSee('Utilisateurs du groupe');
    }
}
