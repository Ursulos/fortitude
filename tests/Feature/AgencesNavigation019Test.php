<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

final class AgencesNavigation019Test extends TestCase
{
    private bool $transactionOuverte = false;
    private int $societeA;
    private int $societeB;
    private User $direction;
    private User $directionB;
    private User $lecture;
    private User $commercial;

    protected function setUp(): void
    {
        parent::setUp();
        $cfg = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || ! is_array($cfg) || ($cfg['database'] ?? '') !== 'fortitude_test'
            || ($cfg['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($cfg['port'] ?? '') !== '3307'
            || ! in_array($cfg['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            throw new LogicException('ARRÊT : tests 019 exclusivement sur fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || ! str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : connexion MySQL de test non reconnue.');
        }
        foreach (['agences', 'clients', 'users', 'societes', 'user_societes', 'audit_log'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException('Table requise manquante : '.$table);
            }
        }
        DB::beginTransaction();
        $this->transactionOuverte = true;
        $this->societeA = (int) DB::table('societes')->insertGetId(['code'=>'T019A','nom'=>'Société test A','actif'=>1]);
        $this->societeB = (int) DB::table('societes')->insertGetId(['code'=>'T019B','nom'=>'Société test B','actif'=>1]);
        $this->direction = $this->user('direction019','aucun');
        $this->directionB = $this->user('directionb019','aucun');
        $this->lecture = $this->user('lecture019','lecture');
        $this->commercial = $this->user('commercial019','aucun');
        DB::table('user_societes')->insert([
            ['user_id'=>$this->direction->id,'societe_id'=>$this->societeA,'role'=>'direction'],
            ['user_id'=>$this->directionB->id,'societe_id'=>$this->societeB,'role'=>'direction'],
            ['user_id'=>$this->commercial->id,'societe_id'=>$this->societeA,'role'=>'commercial'],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->transactionOuverte) {
                while (DB::transactionLevel() > 0) { DB::rollBack(); }
            }
        } finally {
            $this->transactionOuverte = false;
            parent::tearDown();
        }
    }

    private function user(string $nom, string $groupe): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'nom'=>$nom,'email'=>$nom.'@example.test',
            'password_hash'=>password_hash('FortitudeTest019!', PASSWORD_ARGON2ID),
            'acces_groupe'=>$groupe,'actif'=>1,
        ]);
        return User::query()->findOrFail($id);
    }

    private function connecter(User $user, ?int $societe = null): void
    {
        $this->actingAs($user)->withSession([
            'societe_active_id'=>$societe ?? $this->societeA,
            'fortitude_mfa_user_id'=>$user->id,
        ]);
    }

    private function agence(int $societe, string $code): int
    {
        return (int) DB::table('agences')->insertGetId([
            'societe_id'=>$societe,'code'=>$code,'nom'=>'Agence '.$code,'actif'=>1,
        ]);
    }

    private function client(int $societe, string $code, ?int $agence): int
    {
        return (int) DB::table('clients')->insertGetId([
            'societe_id'=>$societe,'code'=>$code,'nom'=>'Client '.$code,
            'agence_id'=>$agence,'actif'=>1,
        ]);
    }

    public function test_direction_locale_cree_une_agence_avec_audit(): void
    {
        $this->connecter($this->direction);
        $this->post(route('agences019.store'), ['code'=>' tan01 ', 'nom'=>'Agence Tananarive','actif'=>1])
            ->assertRedirect(route('agences019.index'));
        $id = DB::table('agences')->where('societe_id',$this->societeA)->where('code','TAN01')->value('id');
        $this->assertNotNull($id);
        $this->assertSame(1, DB::table('audit_log')->where('societe_id',$this->societeA)
            ->where('table_name','agences')->where('row_id',$id)->where('action','create')->count());
    }

    public function test_lecture_groupe_ne_peut_pas_creer_ni_modifier(): void
    {
        $agence = $this->agence($this->societeA,'LA');
        $this->connecter($this->lecture);
        $this->get(route('agences019.index'))->assertOk();
        $this->post(route('agences019.store'), ['code'=>'NEW','nom'=>'Nouvelle','actif'=>1])->assertForbidden();
        $this->put(route('agences019.update',$agence), ['code'=>'LA','nom'=>'Modifiée','actif'=>1])->assertForbidden();
        $this->assertSame('Agence LA',DB::table('agences')->where('id',$agence)->value('nom'));
    }

    public function test_commercial_consulte_sans_administrer(): void
    {
        $this->agence($this->societeA,'LOCAL');
        $this->connecter($this->commercial);
        $this->get(route('agences019.index'))->assertOk()->assertSee('LOCAL');
        $this->post(route('agences019.store'), ['code'=>'NO','nom'=>'Non','actif'=>1])->assertForbidden();
    }

    public function test_une_direction_ne_modifie_pas_agence_autre_societe(): void
    {
        $agence = $this->agence($this->societeB,'EXTERNE');
        $this->connecter($this->direction);
        $this->put(route('agences019.update',$agence), ['code'=>'EXTERNE','nom'=>'Intrusion','actif'=>1])
            ->assertForbidden();
        $this->assertSame('Agence EXTERNE',DB::table('agences')->where('id',$agence)->value('nom'));
    }

    public function test_code_agence_unique_dans_societe_et_reutilisable_autre_societe(): void
    {
        $this->agence($this->societeB,'PARTAGE');
        $this->connecter($this->direction);
        $this->post(route('agences019.store'), ['code'=>'PARTAGE','nom'=>'Locale','actif'=>1])
            ->assertRedirect(route('agences019.index'));
        $this->post(route('agences019.store'), ['code'=>'PARTAGE','nom'=>'Doublon','actif'=>1])
            ->assertSessionHasErrors('code');
    }

    public function test_desactivation_refusee_si_agence_possede_des_clients(): void
    {
        $agence = $this->agence($this->societeA,'UTILISEE');
        $this->client($this->societeA,'C019A',$agence);
        $this->connecter($this->direction);
        $this->put(route('agences019.update',$agence), [
            'code'=>'UTILISEE','nom'=>'Agence utilisée','actif'=>0,
        ])->assertSessionHasErrors('actif');
        $this->assertSame(1,(int) DB::table('agences')->where('id',$agence)->value('actif'));
    }

    public function test_desactivation_libre_si_agence_sans_client_et_audit(): void
    {
        $agence = $this->agence($this->societeA,'LIBRE');
        $this->connecter($this->direction);
        $this->put(route('agences019.update',$agence), [
            'code'=>'LIBRE','nom'=>'Agence libre','actif'=>0,
        ])->assertRedirect(route('agences019.index'));
        $this->assertSame(0,(int) DB::table('agences')->where('id',$agence)->value('actif'));
        $this->assertSame(1,DB::table('audit_log')->where('societe_id',$this->societeA)
            ->where('table_name','agences')->where('row_id',$agence)->where('action','update')->count());
    }

    public function test_client_filtre_agence_en_preservant_isolation(): void
    {
        $agenceA = $this->agence($this->societeA,'AG1');
        $agenceA2 = $this->agence($this->societeA,'AG2');
        $agenceB = $this->agence($this->societeB,'AG1');
        $this->client($this->societeA,'VISIBLE1',$agenceA);
        $this->client($this->societeA,'CACHE2',$agenceA2);
        $this->client($this->societeB,'CACHE3',$agenceB);
        $this->connecter($this->direction);
        $this->get(route('clients.index',['agence_id'=>$agenceA]))
            ->assertOk()->assertSee('VISIBLE1')->assertDontSee('CACHE2')->assertDontSee('CACHE3');
        $this->get(route('clients.index',['agence_id'=>$agenceB]))
            ->assertSessionHasErrors('agence_id');
    }

    public function test_navigation_accorde_les_liens_selon_droits(): void
    {
        $this->connecter($this->direction);
        $this->get(route('agences019.index'))->assertOk()
            ->assertSee('Clients et agences')
            ->assertSee('Agences');
    }

    public function test_codes_agences_invalides_refuses(): void
    {
        $this->connecter($this->direction);
        $this->post(route('agences019.store'), ['code'=>'COD E','nom'=>'Agence','actif'=>1])
            ->assertSessionHasErrors('code');
        $this->assertSame(0, DB::table('agences')->where('societe_id',$this->societeA)->count());
    }
}
