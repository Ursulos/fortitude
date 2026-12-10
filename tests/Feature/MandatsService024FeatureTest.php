<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\MandatsService024Controller;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Models\User;
use App\Services\GouvernanceGroupe017;
use App\Services\MandatsService024;
use App\Support\AccesCommercial;
use App\Support\AccesMfa;
use App\Support\AccesOperations;
use App\Support\AccesResiliation021J;
use App\Support\AccesTravail018;
use App\Support\ModulesSocietes022;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\CompteurSocietes024;
use Tests\TestCase;

final class MandatsService024FeatureTest extends TestCase
{
    private int $p;   // société prestataire
    private int $c;   // société cliente
    private int $x;   // société tierce
    private User $admin;
    private User $lecteurGroupe;
    private User $sansGroupe;
    private MandatsService024 $service;

    protected function setUp(): void
    {
        parent::setUp();
        $config = DB::connection()->getConfig();
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS utilisateur');
        if (config('app.env') !== 'testing' || ($config['driver'] ?? '') !== 'mysql'
            || ($config['database'] ?? '') !== 'fortitude_test'
            || ($config['username'] ?? '') !== 'fortitude_test_user'
            || (int) ($config['port'] ?? 0) !== 3307
            || $reel->nom !== 'fortitude_test'
            || ! str_starts_with((string) $reel->utilisateur, 'fortitude_test_user@')) {
            throw new \LogicException('ARRÊT : la suite 024 exige fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'mandats_service_024',
            'restrictions_roles_modules_022', 'modules_societes_022'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        DB::beginTransaction();
        $ids = [];
        for ($i = 254; $i >= 201 && count($ids) < 3; $i--) {
            if (! DB::table('societes')->where('id', $i)->exists()) {
                DB::table('societes')->insert(['id' => $i, 'code' => 'T024'.$i, 'nom' => 'Société de test 024 '.$i, 'actif' => 1]);
                $ids[] = $i;
            }
        }
        if (count($ids) !== 3) {
            throw new \LogicException('Trois identifiants temporaires sont nécessaires pour 024.');
        }
        [$this->p, $this->c, $this->x] = $ids;
        $this->admin = $this->utilisateur('complet');
        $this->lecteurGroupe = $this->utilisateur('lecture');
        $this->sansGroupe = $this->utilisateur('aucun');
        $this->service = app(MandatsService024::class);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        CompteurSocietes024::restaurer();
        parent::tearDown();
    }

    private function utilisateur(string $groupe = 'aucun', ?int $appartenance = null): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Compte de test 024', 'email' => 'test024'.bin2hex(random_bytes(7)).'@example.invalid',
            'password_hash' => password_hash('CompteDeTest024!', PASSWORD_ARGON2ID),
            'acces_groupe' => $groupe, 'actif' => 1, 'societe_appartenance_id' => $appartenance,
        ]);
        $u = new User();
        $u->id = (int) $id;
        $u->actif = 1;
        $u->acces_groupe = $groupe;
        return $u;
    }

    private function collaborateur(string $role, ?int $societe = null, ?int $appartenance = null): User
    {
        $societe ??= $this->p;
        $u = $this->utilisateur('aucun', $appartenance ?? $societe);
        DB::table('user_societes')->insert(['user_id' => $u->id, 'societe_id' => $societe, 'role' => $role]);
        return $u;
    }

    private function role(User $u, int $societe): array
    {
        return DB::table('user_societes')->where('user_id', $u->id)->where('societe_id', $societe)
            ->orderBy('role')->pluck('role')->all();
    }

    private function derive(User $u, int $societe): array
    {
        return DB::table('user_societes')->where('user_id', $u->id)->where('societe_id', $societe)
            ->whereNotNull('mandat_id')->orderBy('role')->pluck('role')->all();
    }

    private function peut(User $u, int $societe, string $module, bool $ecriture = false): bool
    {
        return ModulesSocietes022::autoriseDansSociete($u, $societe, $module, $ecriture);
    }

    private function mandat(string $service, ?int $de = null, ?int $vers = null): int
    {
        return $this->service->creer($this->admin, $de ?? $this->p, $vers ?? $this->c, $service);
    }

    public function test_mandat_donne_les_roles_du_service_aux_seuls_collaborateurs_de_la_prestataire(): void
    {
        $compta = $this->collaborateur('comptable');
        $recouvr = $this->collaborateur('recouvrement');
        $direction = $this->collaborateur('direction');
        $commercial = $this->collaborateur('commercial');
        $sansAppartenance = $this->utilisateur();
        DB::table('user_societes')->insert(['user_id' => $sansAppartenance->id, 'societe_id' => $this->p, 'role' => 'comptable']);
        $autreSociete = $this->collaborateur('comptable', $this->x);

        $mandat = $this->mandat('comptabilite');

        self::assertSame(['comptable'], $this->derive($compta, $this->c));
        self::assertSame(['recouvrement'], $this->derive($recouvr, $this->c));
        self::assertSame([], $this->role($direction, $this->c), 'la direction n’est jamais dérivée');
        self::assertSame([], $this->role($commercial, $this->c), 'rôle hors service');
        self::assertSame([], $this->role($sansAppartenance, $this->c), 'sans société d’appartenance');
        self::assertSame([], $this->role($autreSociete, $this->c), 'collaborateur d’une autre société');
        self::assertSame($mandat, (int) DB::table('user_societes')->where('user_id', $compta->id)
            ->where('societe_id', $this->c)->value('mandat_id'));
        $audit = DB::table('audit_log')->where('societe_id', $this->c)->where('table_name', 'user_societes')
            ->where('row_id', $compta->id)->where('action', 'create')->value('apres');
        self::assertStringContainsString('"origine":"mandat"', (string) $audit);
    }

    public function test_aucune_propagation_en_chaine(): void
    {
        $compta = $this->collaborateur('comptable');
        $this->mandat('comptabilite', $this->p, $this->c);
        $this->mandat('comptabilite', $this->c, $this->x);
        self::assertSame(['comptable'], $this->derive($compta, $this->c));
        self::assertSame([], $this->role($compta, $this->x), 'un accès dérivé ne se re-propage pas');
        $localC = $this->collaborateur('comptable', $this->c);
        $this->service->synchroniser($this->admin); // insertion directe en base : la commande de synchro rattrape
        self::assertSame(['comptable'], $this->derive($localC, $this->x), 'un vrai collaborateur de C est bien dérivé vers X');
    }

    public function test_revocation_immediate_et_reactivation(): void
    {
        $compta = $this->collaborateur('comptable');
        $id = $this->mandat('comptabilite');
        self::assertTrue($this->peut($compta, $this->c, 'facturation', true));
        $this->service->revoquer($this->admin, $id, 'Fin de la prestation');
        self::assertSame([], $this->role($compta, $this->c));
        self::assertFalse($this->peut($compta, $this->c, 'facturation', true));
        // Audit du mandat : 2 lignes à la création (prestataire + cliente) et 2 à la révocation.
        self::assertSame(4, DB::table('audit_log')->where('table_name', 'mandats_service_024')->where('row_id', $id)->count());
        self::assertSame($id, $this->mandat('comptabilite'), 'la réactivation réutilise le mandat');
        self::assertSame(['comptable'], $this->derive($compta, $this->c));
    }

    public function test_profil_comptabilite_limite_aux_modules_du_service(): void
    {
        $compta = $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        foreach (['facturation', 'fournisseurs', 'tresorerie', 'resultats', 'recouvrement', 'importations'] as $m) {
            self::assertTrue($this->peut($compta, $this->c, $m, true), "$m écriture");
        }
        foreach (['clients', 'contrats', 'catalogue'] as $m) {
            self::assertTrue($this->peut($compta, $this->c, $m), "$m lecture");
            self::assertFalse($this->peut($compta, $this->c, $m, true), "$m écriture interdite");
        }
        foreach (['commercial', 'stock', 'operations', 'resiliations', 'travail'] as $m) {
            self::assertFalse($this->peut($compta, $this->c, $m), "$m interdit");
        }
        // Non-régression : un comptable LOCAL de C garde le comportement historique (héritage).
        $local = $this->collaborateur('comptable', $this->c);
        self::assertTrue($this->peut($local, $this->c, 'commercial'));
        self::assertTrue($this->peut($this->admin, $this->c, 'stock', true));
    }

    public function test_profils_commercial_juridique_et_intervention(): void
    {
        $commercial = $this->collaborateur('commercial');
        $juriste = $this->collaborateur('juridique');
        $intervenant = $this->collaborateur('intervenant');
        $this->mandat('commercial');
        $this->mandat('juridique');
        $this->mandat('intervention');

        self::assertTrue($this->peut($commercial, $this->c, 'commercial', true));
        self::assertFalse($this->peut($commercial, $this->c, 'clients', true));
        self::assertFalse($this->peut($commercial, $this->c, 'facturation'));
        self::assertFalse($this->peut($commercial, $this->c, 'stock'));

        self::assertTrue($this->peut($juriste, $this->c, 'resiliations'));
        self::assertFalse($this->peut($juriste, $this->c, 'resiliations', true));
        self::assertTrue($this->peut($juriste, $this->c, 'contrats'));
        self::assertTrue($this->peut($juriste, $this->c, 'travail', true));
        foreach (['facturation', 'operations', 'commercial', 'stock', 'tresorerie'] as $m) {
            self::assertFalse($this->peut($juriste, $this->c, $m), "juriste : $m");
        }

        self::assertTrue($this->peut($intervenant, $this->c, 'operations', true));
        self::assertTrue($this->peut($intervenant, $this->c, 'travail', true));
        foreach (['facturation', 'commercial', 'resiliations', 'stock', 'recouvrement'] as $m) {
            self::assertFalse($this->peut($intervenant, $this->c, $m), "intervenant : $m");
        }
    }

    public function test_roles_de_service_seuls_sont_limites_meme_dans_leur_societe_dorigine(): void
    {
        $juriste = $this->collaborateur('juridique');
        $intervenant = $this->collaborateur('intervenant');
        self::assertTrue($this->peut($juriste, $this->p, 'contrats'));
        self::assertFalse($this->peut($juriste, $this->p, 'contrats', true));
        self::assertFalse($this->peut($juriste, $this->p, 'facturation'));
        self::assertTrue($this->peut($intervenant, $this->p, 'operations', true));
        self::assertFalse($this->peut($intervenant, $this->p, 'facturation'));
        self::assertFalse($this->peut($intervenant, $this->p, 'commercial'));
    }

    public function test_les_restrictions_022_par_role_restent_applicables_aux_acces_de_mandat(): void
    {
        $compta = $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        DB::table('restrictions_roles_modules_022')->insert([
            'societe_id' => $this->c, 'role' => 'comptable', 'module' => 'tresorerie',
            'restriction' => 'bloque', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('restrictions_roles_modules_022')->insert([
            'societe_id' => $this->c, 'role' => 'comptable', 'module' => 'resultats',
            'restriction' => 'lecture', 'created_at' => now(), 'updated_at' => now(),
        ]);
        self::assertFalse($this->peut($compta, $this->c, 'tresorerie'));
        self::assertTrue($this->peut($compta, $this->c, 'resultats'));
        self::assertFalse($this->peut($compta, $this->c, 'resultats', true));
        DB::table('modules_societes_022')->insert(['societe_id' => $this->c, 'module' => 'facturation',
            'actif' => 0, 'created_at' => now(), 'updated_at' => now()]);
        self::assertFalse($this->peut($compta, $this->c, 'facturation'), 'module désactivé chez la cliente');
    }

    public function test_controles_de_politique_et_mfa_pour_les_nouveaux_acces(): void
    {
        $intervenant = $this->collaborateur('intervenant');
        $juriste = $this->collaborateur('juridique');
        $recouvr = $this->collaborateur('recouvrement');
        $this->mandat('intervention');
        $this->mandat('juridique');
        $this->mandat('comptabilite');

        session()->put('societe_active_id', $this->c);
        self::assertTrue(AccesOperations::ecrire($intervenant));
        self::assertTrue(AccesTravail018::ecrire($intervenant));
        self::assertFalse(AccesCommercial::ecrire($intervenant));
        self::assertTrue(AccesResiliation021J::voir($juriste));
        self::assertFalse(AccesResiliation021J::demander($juriste));
        self::assertFalse(AccesResiliation021J::voir($intervenant));
        self::assertTrue(AccesTravail018::ecrire($juriste));
        self::assertFalse(AccesOperations::ecrire($juriste));

        // MFA : tout accès issu d'un mandat l'exige ; un recouvrement purement local ne l'exige pas (historique).
        self::assertTrue(AccesMfa::requis($recouvr));
        self::assertTrue(AccesMfa::requis($intervenant));
        $localSeul = $this->collaborateur('recouvrement', $this->x);
        self::assertFalse(AccesMfa::requis($localSeul));
    }

    public function test_attribution_locale_remplace_lacces_derive_et_retrait_dun_derive_est_refuse(): void
    {
        $compta = $this->collaborateur('comptable');
        $id = $this->mandat('comptabilite');
        $gouv = app(GouvernanceGroupe017::class);
        try {
            $gouv->retirerRoleLocal($this->admin, $this->c, $compta->id, 'comptable');
            self::fail('Retrait d’un accès dérivé : refus attendu');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('role', $e->errors());
        }
        self::assertSame(['comptable'], $this->derive($compta, $this->c));

        $gouv->attribuerRoleLocal($this->admin, $this->c, $compta->id, 'comptable');
        self::assertSame([], $this->derive($compta, $this->c), 'devenu local');
        self::assertSame(['comptable'], $this->role($compta, $this->c));
        $this->service->revoquer($this->admin, $id, 'Fin de la prestation');
        self::assertSame(['comptable'], $this->role($compta, $this->c), 'le rôle local survit à la révocation');

        $this->expectException(ValidationException::class);
        $gouv->attribuerRoleLocal($this->admin, $this->c, $compta->id, 'comptable');
    }

    public function test_retrait_du_role_dorigine_retire_lacces_derive(): void
    {
        $compta = $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        self::assertSame(['comptable'], $this->derive($compta, $this->c));
        app(GouvernanceGroupe017::class)->retirerRoleLocal($this->admin, $this->p, $compta->id, 'comptable');
        self::assertSame([], $this->role($compta, $this->c));
        app(GouvernanceGroupe017::class)->attribuerRoleLocal($this->admin, $this->p, $compta->id, 'comptable');
        self::assertSame(['comptable'], $this->derive($compta, $this->c), 'le rôle d’origine rétabli rouvre l’accès');
    }

    public function test_validation_et_droits_de_gestion_des_mandats(): void
    {
        $cas = [
            'même société' => [$this->p, $this->p, 'comptabilite', 'societe_cliente_id'],
            'service inconnu' => [$this->p, $this->c, 'inconnu', 'service'],
        ];
        foreach ($cas as $nom => [$de, $vers, $service, $champ]) {
            try {
                $this->service->creer($this->admin, $de, $vers, $service);
                self::fail('Refus attendu : '.$nom);
            } catch (ValidationException $e) {
                self::assertArrayHasKey($champ, $e->errors(), $nom);
            }
        }
        DB::table('societes')->where('id', $this->x)->update(['actif' => 0]);
        try {
            $this->service->creer($this->admin, $this->p, $this->x, 'comptabilite');
            self::fail('société inactive');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('societe_prestataire_id', $e->errors());
        }
        $id = $this->mandat('comptabilite');
        try {
            $this->mandat('comptabilite');
            self::fail('doublon actif');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('service', $e->errors());
        }
        foreach ([$this->lecteurGroupe, $this->sansGroupe] as $acteur) {
            foreach ([
                fn () => $this->service->creer($acteur, $this->p, $this->x, 'juridique'),
                fn () => $this->service->revoquer($acteur, $id, 'Motif suffisant'),
                fn () => $this->service->definirAppartenance($acteur, $this->admin->id, $this->p),
            ] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        try {
            $this->service->revoquer($this->admin, $id, 'abc');
            self::fail('motif trop court');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('motif', $e->errors());
        }
        $this->service->revoquer($this->admin, $id, 'Fin de la prestation');
        try {
            $this->service->revoquer($this->admin, $id, 'Deuxième tentative');
            self::fail('404 attendu');
        } catch (HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    public function test_changement_de_societe_dappartenance_ouvre_et_ferme_les_acces(): void
    {
        $u = $this->utilisateur();
        DB::table('user_societes')->insert(['user_id' => $u->id, 'societe_id' => $this->p, 'role' => 'comptable']);
        $this->mandat('comptabilite');
        self::assertSame([], $this->role($u, $this->c));
        $this->service->definirAppartenance($this->admin, $u->id, $this->p);
        self::assertSame(['comptable'], $this->derive($u, $this->c));
        $this->service->definirAppartenance($this->admin, $u->id, $this->x);
        self::assertSame([], $this->role($u, $this->c));
        $this->service->definirAppartenance($this->admin, $u->id, $this->p);
        $this->service->definirAppartenance($this->admin, $u->id, null);
        self::assertSame([], $this->role($u, $this->c));
        self::assertGreaterThanOrEqual(4, DB::table('audit_log')->where('table_name', 'users')->where('row_id', $u->id)->count());
        $this->expectException(ValidationException::class);
        $this->service->definirAppartenance($this->admin, $u->id, 999);
    }

    public function test_synchronisation_idempotente_detection_des_ecarts_et_garde_immediate(): void
    {
        $compta = $this->collaborateur('comptable');
        $id = $this->mandat('comptabilite');
        self::assertSame(0, $this->service->ecarts());
        self::assertSame(['ajoutes' => 0, 'retires' => 0], $this->service->synchroniser($this->admin));

        // Dérive 1 : ligne dérivée supprimée « à la main ».
        DB::table('user_societes')->where('user_id', $compta->id)->where('societe_id', $this->c)->delete();
        self::assertSame(1, $this->service->ecarts());
        self::assertSame(['ajoutes' => 1, 'retires' => 0], $this->service->synchroniser($this->admin));

        // Dérive 2 : ligne dérivée illégitime (collaborateur non éligible) rattachée à un mandat actif.
        $intrus = $this->utilisateur('aucun', $this->x);
        DB::table('user_societes')->insert(['user_id' => $intrus->id, 'societe_id' => $this->c, 'role' => 'comptable', 'mandat_id' => $id]);
        self::assertSame(1, $this->service->ecarts());
        self::assertSame(['ajoutes' => 0, 'retires' => 1], $this->service->synchroniser($this->admin));
        self::assertSame([], $this->role($intrus, $this->c));

        // Garde immédiate : mandat désactivé directement en base, SANS resynchronisation.
        DB::table('mandats_service_024')->where('id', $id)->update(['actif' => 0]);
        self::assertFalse($this->peut($compta, $this->c, 'facturation', true), 'refus immédiat sans attendre la synchro');
        self::assertSame(1, $this->service->ecarts());
    }

    public function test_societe_cliente_inactive_retire_les_acces(): void
    {
        $compta = $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        DB::table('societes')->where('id', $this->c)->update(['actif' => 0]);
        $this->service->synchroniser($this->admin);
        self::assertSame([], $this->role($compta, $this->c));
        DB::table('societes')->where('id', $this->c)->update(['actif' => 1]);
        $this->service->synchroniser($this->admin);
        self::assertSame(['comptable'], $this->derive($compta, $this->c));
    }

    public function test_commande_de_synchronisation(): void
    {
        $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        $this->artisan('fortitude:synchroniser-mandats', ['--simuler' => true])->assertExitCode(0);
        $this->artisan('fortitude:synchroniser-mandats')->assertExitCode(0);
    }

    public function test_requetes_http_de_bout_en_bout_avec_un_acces_derive(): void
    {
        $compta = $this->collaborateur('comptable');
        $id = $this->mandat('comptabilite');
        $session = ['societe_active_id' => $this->c, 'fortitude_mfa_user_id' => $compta->id];

        // Sans validation MFA : un accès issu d'un mandat exige la double authentification.
        $this->actingAs($compta)->withSession(['societe_active_id' => $this->c])
            ->get('/factures')->assertRedirect();

        foreach (['/factures', '/tresorerie', '/clients'] as $url) {
            $this->actingAs($compta)->withSession($session)->get($url)->assertOk();
        }
        foreach (['/stock', '/commercial', '/operations'] as $url) {
            $this->actingAs($compta)->withSession($session)->get($url)->assertForbidden();
        }
        // Les pages de groupe restent fermées à un collaborateur de service.
        foreach (['/groupe/mandats', '/groupe/refacturations', '/groupe/gouvernance'] as $url) {
            $this->actingAs($compta)->withSession($session)->get($url)->assertForbidden();
        }

        $this->service->revoquer($this->admin, $id, 'Fin de la prestation');
        $this->actingAs($compta)->withSession($session)->get('/factures')->assertForbidden();
    }

    public function test_routes_protegees_par_la_chaine_de_securite(): void
    {
        $attendues = ['mandats024.index' => 'GET', 'mandats024.store' => 'POST', 'mandats024.synchroniser' => 'POST',
            'mandats024.appartenance' => 'PATCH', 'mandats024.revoquer' => 'PATCH'];
        foreach ($attendues as $nom => $methode) {
            $route = Route::getRoutes()->getByName($nom);
            self::assertNotNull($route, $nom);
            self::assertContains($methode, $route->methods(), $nom);
            $middlewares = $route->gatherMiddleware();
            self::assertContains('auth', $middlewares, $nom);
            self::assertContains(VerifierMfaFortitude::class, $middlewares, $nom);
            self::assertContains(LectureGroupeSeulement::class, $middlewares, $nom);
        }
    }

    public function test_page_se_rend_et_echappe_le_contenu(): void
    {
        DB::table('societes')->where('id', $this->p)->update(['nom' => '<script>alert(1)</script>']);
        $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        $this->actingAs($this->admin);
        session()->put('societe_active_id', $this->c);
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $requete = Request::create('/groupe/mandats');
        $requete->setUserResolver(fn () => $this->admin);
        $html = app(MandatsService024Controller::class)->index($requete, $this->service)->render();
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('Mandats de service entre sociétés', $html);
        self::assertStringContainsString('Accès dérivés effectifs', $html);
    }
}
