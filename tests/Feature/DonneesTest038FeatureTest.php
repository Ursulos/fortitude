<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\DonneesTest038;
use App\Support\AccesMfa;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use Tests\Concerns\CompteurSocietes024;
use Tests\TestCase;

final class DonneesTest038FeatureTest extends TestCase
{
    private bool $transactionOuverte = false;
    private DonneesTest038 $donnees;

    protected function setUp(): void
    {
        parent::setUp();
        $config = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || ($config['database'] ?? '') !== 'fortitude_test' || ($config['username'] ?? '') !== 'fortitude_test_user' || (string) ($config['port'] ?? '') !== '3307') {
            throw new LogicException('ARRÊT : tests 038 réservés à fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test' || ! str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : connexion MySQL de test non reconnue.');
        }
        DB::beginTransaction();
        $this->transactionOuverte = true;
        $this->donnees = app(DonneesTest038::class);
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

    private function user(string $local): User
    {
        return User::query()->where('email', $local.'.test@fortitude.test')->firstOrFail();
    }

    private function societe(string $code): int
    {
        return (int) DB::table('societes')->where('code', $code)->value('id');
    }

    /** @return array<string,int> */
    private function compteurs(): array
    {
        $t = static fn (string $table, ?callable $f = null) => (int) ($f ? $f(DB::table($table)) : DB::table($table))->count();

        return ['users' => $t('users', fn ($q) => $q->where('email', 'like', '%@fortitude.test')), 'clients' => $t('clients', fn ($q) => $q->where('code', 'like', 'TEST-%')),
            'sites' => $t('sites_clients', fn ($q) => $q->where('code', 'like', 'TEST-%')), 'contacts' => $t('contacts_clients', fn ($q) => $q->where('nom', 'like', 'Responsable %')),
            'contrats' => $t('contrats_clients', fn ($q) => $q->where('reference', 'like', 'K-TEST-%')), 'roles' => $t('user_societes'), 'demandeurs' => $t('demandeurs_achat_038'),
            'abonnes' => $t('abonnes_alarme_035'), 'contacts_urgence' => $t('contacts_urgence_035'), 'agents' => $t('agents_030'), 'vehicules' => $t('vehicules_033'),
            'mandats' => $t('mandats_service_024'), 'agences' => $t('agences'), 'societes' => $t('societes')];
    }

    public function test_installation_complete(): void
    {
        $r = $this->donnees->installer();
        self::assertSame([6, 12], [$r['societes'], count($r['comptes'])]);
        $societes = DB::table('societes')->whereIn('code', ['NEXORA', 'ARGOS', 'AEGIS24', 'SENTINEL', 'ASTERIA', 'AURION'])->pluck('id', 'code')->all();
        self::assertCount(6, $societes);

        foreach (DonneesTest038::ROLES as $role => $libelle) {
            $u = $this->user($role);
            self::assertSame(['aucun', 1, 0], [$u->acces_groupe, (int) $u->actif, (int) $u->doit_changer_mot_de_passe], $role);
            self::assertTrue(Hash::check(DonneesTest038::MOT_DE_PASSE, (string) $u->password_hash), $role);
            foreach ($societes as $id) {
                self::assertTrue(DB::table('user_societes')->where(['user_id' => $u->id, 'societe_id' => $id, 'role' => $role])->whereNull('mandat_id')->exists(), $role.' dans la société '.$id);
            }
        }
        self::assertSame(['lecture', 'complet'], [$this->user('groupe.lecture')->acces_groupe, $this->user('groupe.complet')->acces_groupe]);
        foreach (['coursier', 'responsable.agence'] as $local) {
            $u = $this->user($local);
            self::assertSame(6, DB::table('demandeurs_achat_038')->where('user_id', $u->id)->where('actif', 1)->whereNotNull('agence_id')->count(), $local);
            self::assertSame(['lecteur'], DB::table('user_societes')->where('user_id', $u->id)->where('societe_id', $societes['AEGIS24'])->pluck('role')->all(), $local);
        }
        self::assertSame(12, DB::table('agences')->whereIn('societe_id', $societes)->whereIn('code', ['SIEGE', 'TOAMASINA'])->count());

        $c = $this->compteurs();
        self::assertSame([18, 24, 18, 18], [$c['clients'], $c['sites'], $c['contacts'], $c['contrats']]);
        self::assertSame(18, DB::table('clients')->where('code', 'like', 'TEST-%')->where('nom', 'like', '% (TEST)')->count());
        self::assertSame(3, DB::table('clients')->where('societe_id', $societes['AURION'])->where('code', 'like', 'TEST-%')->count());
        self::assertSame(2, DB::table('abonnes_alarme_035')->where('societe_id', $societes['AEGIS24'])->where('numero_abonne', 'like', 'TEST-AB-%')->count());
        self::assertSame(4, DB::table('contacts_urgence_035')->where('societe_id', $societes['AEGIS24'])->count());
        self::assertSame(DonneesTest038::MOT_DE_PASSE_VERBAL, Crypt::decryptString((string) DB::table('abonnes_alarme_035')->where('numero_abonne', 'TEST-AB-001')->value('mot_de_passe_chiffre')));
        self::assertSame([2, 1], [DB::table('agents_030')->where('societe_id', $societes['SENTINEL'])->where('matricule', 'like', 'TEST-AG-%')->count(), DB::table('vehicules_033')->where('societe_id', $societes['SENTINEL'])->where('immatriculation', '0000 TEST')->count()]);
        self::assertTrue(DB::table('mandats_service_024')->where('societe_prestataire_id', $societes['SENTINEL'])->where('societe_cliente_id', $societes['AEGIS24'])->where('service', 'intervention')->where('actif', 1)->exists());
    }

    public function test_installation_idempotente(): void
    {
        $this->donnees->installer();
        $avant = $this->compteurs();
        $r = $this->donnees->installer();
        self::assertSame($avant, $this->compteurs());
        self::assertSame(0, $r['clients'], 'aucun nouveau client à la seconde exécution');
        DB::table('users')->where('email', 'direction.test@fortitude.test')->update(['password_hash' => Hash::make('autre-mot-de-passe-12')]);
        $this->donnees->installer();
        self::assertTrue(Hash::check(DonneesTest038::MOT_DE_PASSE, (string) $this->user('direction')->password_hash), 'le mot de passe de test est rétabli');
    }

    public function test_sans_exemples_et_desactivation(): void
    {
        $avant = $this->compteurs();
        $this->donnees->installer(false);
        $apres = $this->compteurs();
        foreach (['abonnes', 'contacts_urgence', 'agents', 'vehicules', 'mandats'] as $cle) {
            self::assertSame($avant[$cle], $apres[$cle], $cle);
        }
        self::assertSame(12, $apres['users'] - $avant['users']);

        self::assertSame(12, $this->donnees->desactiver());
        self::assertSame(0, DB::table('users')->where('email', 'like', '%@fortitude.test')->where('actif', 1)->count());
        self::assertSame(0, DB::table('demandeurs_achat_038')->where('actif', 1)->count());
        self::assertSame(0, $this->donnees->desactiver(), 'rien à désactiver la seconde fois');
        $this->donnees->installer(false);
        self::assertSame(12, DB::table('users')->where('email', 'like', '%@fortitude.test')->where('actif', 1)->count(), 'la commande réactive les comptes de test');
    }

    public function test_la_commande_refuse_la_production(): void
    {
        $avant = $this->compteurs();
        $this->app->detectEnvironment(static fn () => 'production');
        $this->artisan('fortitude:donnees-test')->expectsOutputToContain('Refusé')->assertFailed();
        $this->artisan('fortitude:donnees-test', ['--desactiver' => true])->assertFailed();
        $this->app->detectEnvironment(static fn () => 'testing');
        self::assertSame($avant, $this->compteurs());
        $this->artisan('fortitude:donnees-test')->expectsOutputToContain('Mot de passe commun de tous les comptes : '.DonneesTest038::MOT_DE_PASSE)->assertSuccessful();
        self::assertSame(12, DB::table('users')->where('email', 'like', '%@fortitude.test')->count() - $avant['users']);
    }

    public function test_exception_mfa_limitee_aux_comptes_de_test_en_local(): void
    {
        $this->donnees->installer(false);
        $reel = User::query()->create(['nom' => 'Vrai directeur', 'email' => 'directeur@entreprise-reelle.mg', 'password_hash' => Hash::make('MotDePasseReel2026x'), 'acces_groupe' => 'aucun', 'actif' => 1]);
        DB::table('user_societes')->insert(['user_id' => $reel->id, 'societe_id' => $this->societe('AEGIS24'), 'role' => 'direction']);
        $test = $this->user('direction');
        $groupe = $this->user('groupe.complet');

        config(['fortitude.test_sans_mfa' => false]);
        self::assertSame([true, true, true], [AccesMfa::requis($test), AccesMfa::requis($groupe), AccesMfa::requis($reel)], 'par défaut : double authentification exigée');
        config(['fortitude.test_sans_mfa' => true]);
        self::assertSame([false, false, true], [AccesMfa::requis($test), AccesMfa::requis($groupe), AccesMfa::requis($reel)], 'comptes de test dispensés, comptes réels non');
        $this->app->detectEnvironment(static fn () => 'production');
        self::assertSame([true, true, true], [AccesMfa::requis($test), AccesMfa::requis($groupe), AccesMfa::requis($reel)], 'jamais en production');
        $this->app->detectEnvironment(static fn () => 'testing');
        $faux = User::query()->create(['nom' => 'Imposteur', 'email' => 'direction.test@fortitude.test.evil.com', 'password_hash' => Hash::make('MotDePasseReel2026x'), 'acces_groupe' => 'complet', 'actif' => 1]);
        self::assertTrue(AccesMfa::requis($faux), 'un domaine qui ressemble au domaine de test n’est pas dispensé');
    }

    public function test_chaque_compte_de_test_arrive_sur_une_page_adaptee(): void
    {
        config(['fortitude.test_sans_mfa' => true]);
        $this->donnees->installer();
        $aegis = $this->societe('AEGIS24');
        $parcours = ['direction' => ['/', '/rh', '/achats', '/operations/alarmes'], 'comptable' => ['/', '/commercial/apporteurs/commissions', '/achats'], 'recouvrement' => ['/'], 'commercial' => ['/', '/commercial/apporteurs'],
            'stock' => ['/', '/operations/garde', '/achats'], 'lecteur' => ['/'], 'juridique' => ['/rh'], 'intervenant' => ['/operations/alarmes', '/achats'],
            'groupe.lecture' => ['/', '/operations/alarmes'], 'groupe.complet' => ['/', '/groupe/utilisateurs', '/achats']];
        foreach ($parcours as $local => $pages) {
            $u = $this->user($local);
            foreach ($pages as $page) {
                $this->actingAs($u)->withSession(['societe_active_id' => $aegis, 'fortitude_mfa_user_id' => $u->id])->get($page)->assertOk();
            }
        }
        foreach (['coursier', 'responsable.agence'] as $local) {
            $u = $this->user($local);
            $s = ['societe_active_id' => $aegis, 'fortitude_mfa_user_id' => $u->id];
            $this->actingAs($u)->withSession($s)->get('/achats')->assertOk()->assertSee('Nouvelle demande');
            $this->actingAs($u)->withSession($s)->get('/')->assertRedirect(route('achats.index'));
        }
    }

    public function test_connexion_reelle_avec_un_compte_de_test(): void
    {
        config(['fortitude.test_sans_mfa' => true]);
        $this->donnees->installer(false);
        $this->post('/connexion', ['email' => 'direction.test@fortitude.test', 'password' => DonneesTest038::MOT_DE_PASSE])->assertRedirect();
        $this->assertAuthenticated();
        $this->post('/deconnexion');
        $this->post('/connexion', ['email' => 'coursier.test@fortitude.test', 'password' => 'mauvais-mot-de-passe-1'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }
}
