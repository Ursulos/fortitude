<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\VerifierModuleSociete022;
use App\Models\User;
use App\Services\AdministrationModules022;
use App\Support\ModulesSocietes022;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ModulesSocietes022FeatureTest extends TestCase
{
    private int $societeA;
    private int $societeB;
    private User $administrateur;
    private User $local;
    private User $lecteurGroupe;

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
            throw new \LogicException('ARRÊT : la suite 022 exige fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes', 'users', 'user_societes', 'modules_societes_022',
            'restrictions_roles_modules_022', 'audit_log'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        DB::beginTransaction();
        $ids = [];
        for ($i = 254; $i >= 201 && count($ids) < 2; $i--) {
            if (! DB::table('societes')->where('id', $i)->exists()) {
                DB::table('societes')->insert([
                    'id' => $i, 'code' => 'T022'.$i,
                    'nom' => 'Société de test 022 '.$i, 'actif' => 1,
                ]);
                $ids[] = $i;
            }
        }
        if (count($ids) !== 2) {
            throw new \LogicException('Deux identifiants temporaires sont nécessaires pour 022.');
        }
        [$this->societeA, $this->societeB] = $ids;
        $this->administrateur = $this->creerUtilisateur('complet');
        $this->local = $this->creerUtilisateur('aucun');
        $this->lecteurGroupe = $this->creerUtilisateur('lecture');
        DB::table('user_societes')->insert([
            'user_id' => $this->local->id, 'societe_id' => $this->societeA, 'role' => 'stock',
        ]);
        session()->put('societe_active_id', $this->societeA);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        \Tests\Concerns\CompteurSocietes024::restaurer();
        parent::tearDown();
    }

    private function creerUtilisateur(string $groupe): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Compte de test 022',
            'email' => 'test022'.bin2hex(random_bytes(7)).'@example.invalid',
            'password_hash' => password_hash('CompteDeTest022!', PASSWORD_ARGON2ID),
            'acces_groupe' => $groupe, 'actif' => 1,
        ]);
        $u = new User();
        $u->id = (int) $id;
        $u->actif = 1;
        $u->acces_groupe = $groupe;
        return $u;
    }

    public function test_module_desactive_bloque_meme_direction_groupe(): void
    {
        app(AdministrationModules022::class)->module($this->administrateur, $this->societeA, 'stock', false);
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->administrateur, $this->societeA, 'stock'));
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'stock'));
        self::assertTrue(ModulesSocietes022::autoriseDansSociete($this->administrateur, $this->societeB, 'stock'));
    }

    public function test_lecture_seule_interdit_les_ecritures_stock_sans_bloquer_lecture(): void
    {
        app(AdministrationModules022::class)->restriction($this->administrateur,
            $this->societeA, 'stock', 'stock', 'lecture');
        self::assertTrue(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'stock'));
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'stock', true));
        self::assertTrue(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'resiliations'));
    }

    public function test_role_bloque_puis_retour_heritage_et_audit(): void
    {
        $service = app(AdministrationModules022::class);
        $service->restriction($this->administrateur, $this->societeA, 'stock', 'stock', 'bloque');
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'stock'));
        $service->restriction($this->administrateur, $this->societeA, 'stock', 'stock', 'heritage');
        self::assertTrue(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'stock', true));
        self::assertSame(2, DB::table('audit_log')->where('societe_id', $this->societeA)
            ->where('table_name', 'restrictions_roles_modules_022')->count());
        self::assertSame(0, DB::table('restrictions_roles_modules_022')->where('societe_id', $this->societeA)->count());
    }

    public function test_lecture_groupe_et_societes_separees(): void
    {
        self::assertTrue(ModulesSocietes022::autoriseDansSociete($this->lecteurGroupe,
            $this->societeA, 'clients'));
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->lecteurGroupe,
            $this->societeB, 'clients', true));
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->local,
            $this->societeB, 'stock'));
    }

    public function test_middleware_verifie_routes_et_bloque_url_directe(): void
    {
        app(AdministrationModules022::class)->module($this->administrateur, $this->societeA, 'stock', false);
        $route = app('router')->getRoutes()->getByName('stock021i.index');
        self::assertNotNull($route);
        self::assertContains(VerifierModuleSociete022::class,
            app('router')->getRoutes()->getByName('stock021i.index')->gatherMiddleware());
        $request = Request::create('/stock', 'GET');
        $request->setRouteResolver(static fn() => $route);
        $request->setUserResolver(fn() => $this->administrateur);
        $this->expectException(HttpException::class);
        (new VerifierModuleSociete022())->handle($request, static fn() => response('OK'));
    }

    public function test_middleware_accepte_la_route_active_et_admin_groupe(): void
    {
        $route = app('router')->getRoutes()->getByName('stock021i.index');
        $request = Request::create('/stock','GET');
        $request->setRouteResolver(static fn() => $route);
        $request->setUserResolver(fn() => $this->administrateur);
        self::assertSame(200, (new VerifierModuleSociete022())->handle($request,
            static fn() => response('OK'))->getStatusCode());
        self::assertNotNull(app('router')->getRoutes()->getByName('modules022.index'));
    }
}
