<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\TestCase;

final class CentreImports020Test extends TestCase
{
    private int $societe;
    private int $societeB;
    private User $direction;
    private User $lecture;

    protected function setUp(): void
    {
        parent::setUp();
        // Les limites HTTP restent actives dans l'application réelle. Dans cette
        // suite de tests fonctionnels, seul le middleware de rate limiting est
        // désactivé pour éviter un 429 cumulé entre plusieurs requêtes/tests.
        $this->withoutMiddleware(ThrottleRequests::class);
        $cfg = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || ($cfg['database'] ?? '') !== 'fortitude_test'
            || ($cfg['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($cfg['port'] ?? '') !== '3307') {
            throw new LogicException('Tests 020 exclusivement sur fortitude_test (3307).');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test' || ! str_starts_with((string) $reel->compte, 'fortitude_test_user@')) {
            throw new LogicException('Compte MySQL de test incorrect.');
        }
        foreach (['historique_imports_020','societes','users','user_societes','clients','agences'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException('Migration 020 absente : '.$table);
            }
        }
        Storage::fake('local');
        DB::beginTransaction();
        // societes.id est un TINYINT UNSIGNED (1..255). MySQL ne réinitialise pas
        // AUTO_INCREMENT après un ROLLBACK : des exécutions répétées de PHPUnit
        // finiraient donc par épuiser les identifiants générés automatiquement.
        // Les sociétés de test sont transactionnelles : choisir deux IDs libres
        // explicitement évite ce compteur et ne touche pas aux sociétés existantes.
        $occupes = array_fill_keys(array_map('intval', DB::table('societes')->pluck('id')->all()), true);
        $libres = [];
        for ($id = 1; $id <= 255 && count($libres) < 2; $id++) {
            if (! isset($occupes[$id])) {
                $libres[] = $id;
            }
        }
        if (count($libres) !== 2) {
            throw new LogicException('La base de test ne contient pas deux identifiants société libres (1..255).');
        }
        [$this->societe, $this->societeB] = $libres;
        DB::table('societes')->insert([
            ['id'=>$this->societe, 'code'=>'T020A', 'nom'=>'Société A import', 'actif'=>1],
            ['id'=>$this->societeB, 'code'=>'T020B', 'nom'=>'Société B import', 'actif'=>1],
        ]);
        $this->direction = $this->user('direction020', 'aucun');
        $this->lecture = $this->user('lecture020', 'lecture');
        DB::table('user_societes')->insert(['user_id'=>$this->direction->id,'societe_id'=>$this->societe,'role'=>'direction']);
    }

    protected function tearDown(): void
    {
        try {
            while (DB::transactionLevel() > 0) { DB::rollBack(); }
        } finally { parent::tearDown(); }
    }

    private function user(string $nom, string $acces): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'nom' => $nom, 'email' => $nom.'@example.test',
            'password_hash' => password_hash('TestFortitude020!', PASSWORD_ARGON2ID),
            'acces_groupe' => $acces, 'actif' => 1,
        ]);
        return User::query()->findOrFail($id);
    }

    private function connecter(User $user, ?int $societe = null): void
    {
        $this->actingAs($user)->withSession([
            'societe_active_id' => $societe ?? $this->societe,
            'fortitude_mfa_user_id' => $user->id,
        ]);
    }

    public function test_direction_voit_centre_et_historique_de_sa_societe_uniquement(): void
    {
        DB::table('historique_imports_020')->insert([
            'societe_id'=>$this->societeB,'user_id'=>$this->direction->id,
            'type'=>'clients','nombre'=>999,'empreinte_sha256'=>str_repeat('a', 64),'created_at'=>now(),
        ]);
        $this->connecter($this->direction);
        $this->get(route('imports020.index'))->assertOk()->assertSee('Centre d\'importation', false)->assertDontSee('>999<', false);
    }

    public function test_acces_lecture_autorise_consultation_mais_pas_import(): void
    {
        $this->connecter($this->lecture);
        $this->get(route('imports020.index'))
            ->assertOk()
            ->assertSee('Centre d\'importation', false)
            ->assertSee('Consultation seule', false)
            ->assertDontSee('name="fichier"', false)
            ->assertSee('Importation des données', false);
        // Le contrôle serveur demeure obligatoire et n'est pas contourné par
        // le fait que l'interface de consultation est visible.
        $this->post(route('imports020.charger'), [
            'type'=>'clients', 'fichier'=>UploadedFile::fake()->createWithContent('test.csv', "Code;Nom;Actif\nC;N;1\n"),
        ])->assertForbidden();
        $this->post(route('imports020.confirmer'), [
            'jeton'=>str_repeat('b',64), 'confirmation'=>'1',
        ])->assertForbidden();
    }

    public function test_import_client_apres_apercu_cree_audit_et_historique(): void
    {
        $this->connecter($this->direction);
        $this->post(route('imports020.charger'), [
            'type'=>'clients', 'fichier'=>UploadedFile::fake()->createWithContent('test.csv', "Nom;Code;Actif\nClient Test 020;CLI020;1\n"),
        ])->assertRedirect(route('imports020.correspondance'));
        $this->post(route('imports020.preparer'), [
            'mapping'=>['nom'=>'Nom', 'code'=>'Code', 'actif'=>'Actif'],
        ])->assertRedirect(route('imports020.apercu'));
        $this->get(route('imports020.apercu'))->assertOk()->assertSee('Lot prêt');
        $jeton = session('import_centre_020.jeton');
        $this->post(route('imports020.confirmer'), ['jeton'=>$jeton,'confirmation'=>'1'])
            ->assertRedirect(route('imports020.index'));
        $this->assertSame(1, DB::table('clients')->where('societe_id', $this->societe)->where('code','CLI020')->count());
        $this->assertSame(1, DB::table('historique_imports_020')->where('societe_id',$this->societe)->where('type','clients')->count());
    }

    public function test_session_liee_a_la_societe_active(): void
    {
        $this->connecter($this->direction);
        $this->post(route('imports020.charger'), [
            'type'=>'clients', 'fichier'=>UploadedFile::fake()->createWithContent('test.csv', "Nom;Code;Actif\nTest;C020;1\n"),
        ])->assertRedirect(route('imports020.correspondance'));
        $this->withSession(['societe_active_id' => $this->societeB]);
        // Le contrôle d'accès à la nouvelle société se fait en amont du
        // contrôle du jeton de session : 403 est le refus de sécurité voulu.
        $this->get(route('imports020.correspondance'))->assertForbidden();
    }

    public function test_ne_peut_valider_avant_previsualisation(): void
    {
        $this->connecter($this->direction);
        $this->post(route('imports020.confirmer'), ['jeton'=>str_repeat('b',64),'confirmation'=>'1'])->assertNotFound();
        $this->assertSame(0, DB::table('historique_imports_020')->count());
    }
}
