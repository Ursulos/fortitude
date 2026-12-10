<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\TacheOperationnelle;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

final class Travail018Test extends TestCase
{
    private bool $transactionOuverte = false;
    private int $a;
    private int $b;
    private User $direction;
    private User $agent;
    private User $agentB;
    private User $lecteur;
    private User $complet;

    protected function setUp(): void
    {
        parent::setUp();
        $cfg = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || ! is_array($cfg) || ($cfg['database'] ?? '') !== 'fortitude_test'
            || ($cfg['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($cfg['port'] ?? '') !== '3307'
            || ! in_array($cfg['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            throw new LogicException('ARRÊT : tests 018 exclusivement sur fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || ! str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : connexion MySQL 018 de test non reconnue.');
        }
        foreach (['taches_operationnelles', 'notifications', 'audit_log', 'clients',
            'tickets_services', 'contrats_clients', 'users', 'user_societes'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException('Table requise manquante : '.$table);
            }
        }
        DB::beginTransaction();
        $this->transactionOuverte = true;
        $this->a = (int) DB::table('societes')->insertGetId(['code'=>'T018A', 'nom'=>'A 018', 'actif'=>1]);
        $this->b = (int) DB::table('societes')->insertGetId(['code'=>'T018B', 'nom'=>'B 018', 'actif'=>1]);
        $this->direction = $this->user('dir018', 'aucun');
        $this->agent = $this->user('agent018', 'aucun');
        $this->agentB = $this->user('agentb018', 'aucun');
        $this->lecteur = $this->user('lecture018', 'lecture');
        $this->complet = $this->user('complet018', 'complet');
        DB::table('user_societes')->insert([
            ['user_id'=>$this->direction->id, 'societe_id'=>$this->a, 'role'=>'direction'],
            ['user_id'=>$this->agent->id, 'societe_id'=>$this->a, 'role'=>'commercial'],
            ['user_id'=>$this->agentB->id, 'societe_id'=>$this->b, 'role'=>'direction'],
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
            'nom'=>$nom, 'email'=>$nom.'@example.test',
            'password_hash'=>password_hash('FortitudeTest018!', PASSWORD_ARGON2ID),
            'acces_groupe'=>$groupe, 'actif'=>1,
        ]);
        return User::query()->findOrFail($id);
    }

    private function connecter(User $user, ?int $societe = null): void
    {
        $this->actingAs($user)->withSession([
            'societe_active_id'=>$societe ?? $this->a,
            'fortitude_mfa_user_id'=>$user->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function donnees(?int $responsable = null): array
    {
        return [
            'titre'=>'Réviser le dossier de test', 'description'=>'Note de test sans données privées',
            'responsable_user_id'=>$responsable ?? $this->agent->id,
            'priorite'=>'haute', 'echeance_le'=>now()->addDays(2)->toDateString(),
        ];
    }

    private function tache(int $societe, int $responsable, ?int $createur = null, string $titre = 'Tâche de test'): int
    {
        return (int) DB::table('taches_operationnelles')->insertGetId([
            'societe_id'=>$societe, 'responsable_user_id'=>$responsable,
            'created_by'=>$createur ?? $this->direction->id,
            'titre'=>$titre, 'priorite'=>'normale', 'statut'=>'a_faire',
            'echeance_le'=>now()->addDays(1)->toDateString(),
            'created_at'=>now(), 'updated_at'=>now(),
        ]);
    }

    public function test_direction_peut_voir_page_travail(): void
    {
        $this->connecter($this->direction);
        $this->get('/travail')->assertOk()->assertSee('Mon travail');
    }

    public function test_creation_notifie_responsable_et_audite(): void
    {
        $this->connecter($this->direction);
        $this->post('/travail/taches', $this->donnees())->assertRedirect();
        $t = DB::table('taches_operationnelles')->where('societe_id', $this->a)->first();
        self::assertNotNull($t);
        self::assertSame((int) $this->agent->id, (int) $t->responsable_user_id);
        self::assertSame(1, DB::table('notifications')->where('societe_id', $this->a)
            ->where('user_id', $this->agent->id)->where('type', 'tache_attribuee')->count());
        self::assertSame(1, DB::table('audit_log')->where('societe_id', $this->a)
            ->where('table_name', 'taches_operationnelles')->where('action', 'create')->count());
    }

    public function test_creation_pour_soi_ne_notifie_pas(): void
    {
        $this->connecter($this->direction);
        $this->post('/travail/taches', $this->donnees($this->direction->id))->assertRedirect();
        self::assertSame(0, DB::table('notifications')->where('societe_id', $this->a)->count());
    }

    public function test_lecture_groupe_interdit_toute_ecriture(): void
    {
        $this->connecter($this->lecteur);
        $this->get('/travail')->assertOk();
        $this->post('/travail/taches', $this->donnees())->assertForbidden();
        self::assertSame(0, DB::table('taches_operationnelles')->where('societe_id', $this->a)->count());
    }

    public function test_responsable_d_autre_societe_refuse(): void
    {
        $this->connecter($this->direction);
        $this->post('/travail/taches', $this->donnees($this->agentB->id))
            ->assertSessionHasErrors('responsable_user_id');
    }

    public function test_client_autre_societe_refuse(): void
    {
        $clientB = (int) DB::table('clients')->insertGetId([
            'societe_id'=>$this->b, 'code'=>'018B', 'nom'=>'Client B 018',
        ]);
        $this->connecter($this->direction);
        $this->post('/travail/taches', $this->donnees() + ['client_id'=>$clientB])
            ->assertSessionHasErrors('client_id');
    }

    public function test_tache_autre_societe_invisible_et_non_modifiable(): void
    {
        $id = $this->tache($this->b, $this->agentB->id);
        $this->connecter($this->direction);
        $this->get('/travail/taches/'.$id)->assertNotFound();
        $this->patch('/travail/taches/'.$id.'/statut', ['statut'=>'terminee'])->assertNotFound();
    }

    public function test_agent_ne_voit_pas_taches_autres_agents(): void
    {
        $id = $this->tache($this->a, $this->direction->id);
        $this->connecter($this->agent);
        $this->get('/travail/taches/'.$id)->assertForbidden();
    }

    public function test_agent_peut_terminer_tache_attribuee(): void
    {
        $id = $this->tache($this->a, $this->agent->id);
        $this->connecter($this->agent);
        $this->patch('/travail/taches/'.$id.'/statut', ['statut'=>'terminee'])->assertRedirect();
        self::assertSame('terminee', DB::table('taches_operationnelles')->where('id', $id)->value('statut'));
        self::assertSame(1, DB::table('audit_log')->where('row_id', $id)
            ->where('table_name', 'taches_operationnelles')->where('action', 'update')->count());
    }

    public function test_transition_identique_refusee_sans_notification_double(): void
    {
        $id = $this->tache($this->a, $this->agent->id);
        $this->connecter($this->agent);
        $this->patch('/travail/taches/'.$id.'/statut', ['statut'=>'terminee'])->assertRedirect();
        $this->patch('/travail/taches/'.$id.'/statut', ['statut'=>'terminee'])
            ->assertSessionHasErrors('statut');
        self::assertSame(1, DB::table('notifications')->where('societe_id', $this->a)
            ->where('user_id', $this->direction->id)->where('type', 'tache_statut')->count());
    }

    public function test_agent_ne_peut_annuler_tache_creee_par_direction(): void
    {
        $id = $this->tache($this->a, $this->agent->id);
        $this->connecter($this->agent);
        $this->patch('/travail/taches/'.$id.'/statut', ['statut'=>'annulee'])->assertForbidden();
        self::assertSame('a_faire', DB::table('taches_operationnelles')->where('id', $id)->value('statut'));
    }

    public function test_direction_peut_annuler_tache(): void
    {
        $id = $this->tache($this->a, $this->agent->id);
        $this->connecter($this->direction);
        $this->patch('/travail/taches/'.$id.'/statut', ['statut'=>'annulee'])->assertRedirect();
        self::assertSame('annulee', DB::table('taches_operationnelles')->where('id', $id)->value('statut'));
    }

    public function test_responsable_voit_notification_pour_sa_societe(): void
    {
        $id = (int) DB::table('notifications')->insertGetId([
            'societe_id'=>$this->a, 'user_id'=>$this->agent->id,
            'type'=>'tache_attribuee', 'titre'=>'Nouvelle tâche attribuée',
            'created_at'=>now(),
        ]);
        $this->connecter($this->agent);
        $this->patch('/travail/notifications/'.$id.'/lire')->assertRedirect();
        self::assertNotNull(DB::table('notifications')->where('id', $id)->value('lue_at'));
    }

    public function test_notification_autre_utilisateur_interdite(): void
    {
        $id = (int) DB::table('notifications')->insertGetId([
            'societe_id'=>$this->a, 'user_id'=>$this->direction->id,
            'type'=>'tache_attribuee', 'titre'=>'Notification privée', 'created_at'=>now(),
        ]);
        $this->connecter($this->agent);
        $this->patch('/travail/notifications/'.$id.'/lire')->assertNotFound();
        self::assertNull(DB::table('notifications')->where('id', $id)->value('lue_at'));
    }

    public function test_lecture_groupe_ne_peut_marquer_notification_lue(): void
    {
        $id = (int) DB::table('notifications')->insertGetId([
            'societe_id'=>$this->a, 'user_id'=>$this->lecteur->id,
            'type'=>'tache_attribuee', 'titre'=>'Alerte test', 'created_at'=>now(),
        ]);
        $this->connecter($this->lecteur);
        $this->patch('/travail/notifications/'.$id.'/lire')->assertForbidden();
    }

    public function test_la_creation_ne_modifie_pas_la_finance_v2(): void
    {
        $this->connecter($this->direction);
        $this->post('/travail/taches', $this->donnees())->assertRedirect();
        self::assertSame(0, DB::table('factures')->where('societe_id', $this->a)->count());
        self::assertSame(0, DB::table('encaissements')->where('societe_id', $this->a)->count());
        self::assertSame(0, DB::table('avoirs')->where('societe_id', $this->a)->count());
    }

    public function test_groupe_complet_peut_creer_tache_pour_membre_local(): void
    {
        $this->connecter($this->complet);
        $this->post('/travail/taches', $this->donnees())->assertRedirect();
        self::assertSame(1, DB::table('taches_operationnelles')->where('societe_id', $this->a)->count());
    }

    public function test_un_utilisateur_local_peut_voir_ses_taches_en_retard(): void
    {
        $id = $this->tache($this->a, $this->agent->id, $this->direction->id, 'Tâche urgente 018');
        DB::table('taches_operationnelles')->where('id', $id)
            ->update(['echeance_le'=>now()->subDays(3)->toDateString()]);
        $this->connecter($this->agent);
        $this->get('/travail')->assertOk()->assertSee('Tâche urgente 018')->assertSee('Mes tâches en retard');
    }
}
