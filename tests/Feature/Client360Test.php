<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ContactClient;
use App\Models\SiteClient;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

final class Client360Test extends TestCase
{
    private bool $transactionOuverte = false;
    private int $societeA;
    private int $societeB;
    private int $clientA;
    private int $clientB;
    private User $direction;

    protected function setUp(): void
    {
        parent::setUp();
        $c = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || ! is_array($c) || ($c['database'] ?? '') !== 'fortitude_test'
            || ($c['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($c['port'] ?? '') !== '3307'
            || ! in_array($c['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            throw new LogicException('ARRÊT : ces tests sont réservés à fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || ! str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : connexion MySQL réelle non autorisée.');
        }
        foreach (['societes','users','clients','contacts_clients','sites_clients','audit_log'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException('Migration manquante : '.$table);
            }
        }
        DB::beginTransaction();
        $this->transactionOuverte = true;
        $this->societeA = (int) DB::table('societes')->insertGetId([
            'code' => 'C012A', 'nom' => 'Societe test 012 A', 'actif' => 1,
        ]);
        $this->societeB = (int) DB::table('societes')->insertGetId([
            'code' => 'C012B', 'nom' => 'Societe test 012 B', 'actif' => 1,
        ]);
        $uid = (int) DB::table('users')->insertGetId([
            'nom' => 'Direction CRM test', 'email' => 'direction012@example.test',
            'password_hash' => password_hash('MotDePasseTestCRM012!2026', PASSWORD_ARGON2ID),
            'acces_groupe' => 'aucun', 'actif' => 1,
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $uid, 'societe_id' => $this->societeA, 'role' => 'direction',
        ]);
        $this->clientA = (int) DB::table('clients')->insertGetId([
            'societe_id' => $this->societeA, 'code' => 'C012-A', 'nom' => 'Client 012 Autorisé',
        ]);
        $this->clientB = (int) DB::table('clients')->insertGetId([
            'societe_id' => $this->societeB, 'code' => 'C012-B', 'nom' => 'Client 012 Confidentiel',
        ]);
        $this->direction = User::query()->findOrFail($uid);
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

    private function connecter(): void
    {
        $this->actingAs($this->direction)->withSession([
            'societe_active_id' => $this->societeA,
            'fortitude_mfa_user_id' => $this->direction->id,
        ]);
    }

    /** @return array<string, string> */
    private function contact(string $nom = 'Contact 012'): array
    {
        return ['nom' => $nom, 'fonction' => 'Responsable', 'est_principal' => '1',
            'actif' => '1'];
    }

    /** @return array<string, string> */
    private function site(string $code = '012-S'): array
    {
        return ['code' => $code, 'nom' => 'Site de test', 'actif' => '1'];
    }

    public function test_affichage_360_et_etat_v2(): void
    {
        $this->connecter();
        $this->get('/clients/'.$this->clientA.'/360')->assertOk()
            ->assertSee('Client 012 Autorisé')->assertSee('Impayé échu');
    }

    public function test_creation_contact_associee_a_la_bonne_societe(): void
    {
        $this->connecter();
        $this->post('/clients/'.$this->clientA.'/contacts', $this->contact())
            ->assertRedirect('/clients/'.$this->clientA.'/360');
        self::assertSame(1, DB::table('contacts_clients')->where('societe_id', $this->societeA)
            ->where('client_id', $this->clientA)->count());
    }

    public function test_creation_site_associee_a_la_bonne_societe(): void
    {
        $this->connecter();
        $this->post('/clients/'.$this->clientA.'/sites', $this->site())
            ->assertRedirect('/clients/'.$this->clientA.'/360');
        self::assertSame(1, DB::table('sites_clients')->where('societe_id', $this->societeA)
            ->where('client_id', $this->clientA)->count());
    }

    public function test_client_etranger_introuvable(): void
    {
        $this->connecter();
        $this->get('/clients/'.$this->clientB.'/360')->assertNotFound();
        $this->post('/clients/'.$this->clientB.'/contacts', $this->contact())
            ->assertNotFound();
    }

    public function test_modification_contact_etranger_refusee(): void
    {
        $id = (int) DB::table('contacts_clients')->insertGetId([
            'societe_id' => $this->societeB, 'client_id' => $this->clientB,
            'nom' => 'Contact Secret',
        ]);
        $this->connecter();
        $this->put('/clients/'.$this->clientA.'/contacts/'.$id, $this->contact('Fuite'))
            ->assertNotFound();
        self::assertSame('Contact Secret', DB::table('contacts_clients')->where('id', $id)->value('nom'));
    }

    public function test_modification_site_etranger_refusee(): void
    {
        $id = (int) DB::table('sites_clients')->insertGetId([
            'societe_id' => $this->societeB, 'client_id' => $this->clientB,
            'code' => 'SECRET012', 'nom' => 'Site Secret',
        ]);
        $this->connecter();
        $this->put('/clients/'.$this->clientA.'/sites/'.$id, $this->site('FUITE012'))
            ->assertNotFound();
        self::assertSame('Site Secret', DB::table('sites_clients')->where('id', $id)->value('nom'));
    }

    public function test_lecture_groupe_ne_peut_pas_ecrire(): void
    {
        DB::table('users')->where('id', $this->direction->id)->update(['acces_groupe' => 'lecture']);
        $this->direction->refresh();
        $this->connecter();
        $this->get('/clients/'.$this->clientA.'/360')->assertOk();
        $this->post('/clients/'.$this->clientA.'/contacts', $this->contact())->assertForbidden();
        $this->post('/clients/'.$this->clientA.'/sites', $this->site())->assertForbidden();
    }

    public function test_doublon_code_site_refuse(): void
    {
        DB::table('sites_clients')->insert([
            'societe_id' => $this->societeA, 'client_id' => $this->clientA,
            'code' => 'DUP012', 'nom' => 'Site Initial',
        ]);
        $this->connecter();
        $this->post('/clients/'.$this->clientA.'/sites', $this->site('DUP012'))
            ->assertSessionHasErrors('code');
    }

    public function test_second_contact_principal_remplace_le_premier(): void
    {
        $this->connecter();
        $this->post('/clients/'.$this->clientA.'/contacts', $this->contact('Premier'));
        $this->post('/clients/'.$this->clientA.'/contacts', $this->contact('Second'));
        self::assertSame(1, ContactClient::query()->where('client_id', $this->clientA)
            ->where('est_principal', true)->count());
    }

    public function test_chronologie_ne_fuit_pas_autre_societe(): void
    {
        DB::table('factures')->insert([
            'societe_id' => $this->societeB, 'client_id' => $this->clientB,
            'numero' => 'SECRET-012-FA', 'date_facture' => '2026-10-01',
            'montant_ht' => '500.00', 'tva' => '100.00',
        ]);
        $this->connecter();
        $this->get('/clients/'.$this->clientA.'/360')->assertOk()
            ->assertDontSee('SECRET-012-FA');
    }
}
