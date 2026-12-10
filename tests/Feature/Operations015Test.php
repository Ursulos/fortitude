<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

final class Operations015Test extends TestCase
{
    private bool $transactionOuverte = false;
    private int $societeA;
    private int $societeB;
    private User $direction;

    protected function setUp(): void
    {
        parent::setUp();
        $connexion = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || !is_array($connexion) || ($connexion['database'] ?? '') !== 'fortitude_test'
            || ($connexion['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($connexion['port'] ?? '') !== '3307'
            || !in_array($connexion['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            throw new LogicException('ARRÊT : tests 015 strictement réservés à fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || !str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : compte SQL de test non reconnu.');
        }
        foreach (['tickets_services', 'interventions_services', 'plans_maintenance',
            'sites_clients', 'contrats_clients', 'reclamations', 'audit_log', 'factures'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new LogicException('Migration 015/014/012 absente : '.$table);
            }
        }
        DB::beginTransaction();
        $this->transactionOuverte = true;
        $this->societeA = (int) DB::table('societes')->insertGetId([
            'code' => 'T015A', 'nom' => 'Société 015 A', 'actif' => 1,
        ]);
        $this->societeB = (int) DB::table('societes')->insertGetId([
            'code' => 'T015B', 'nom' => 'Société 015 B', 'actif' => 1,
        ]);
        $uid = (int) DB::table('users')->insertGetId([
            'nom' => 'Direction 015', 'email' => 'direction015@example.test',
            'password_hash' => password_hash('FortitudeTest015!2026', PASSWORD_ARGON2ID),
            'acces_groupe' => 'aucun', 'actif' => 1,
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $uid, 'societe_id' => $this->societeA, 'role' => 'direction',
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

    private function client(int $societe, string $code): int
    {
        return (int) DB::table('clients')->insertGetId([
            'societe_id' => $societe, 'code' => $code, 'nom' => 'Client '.$code,
        ]);
    }

    private function site(int $societe, int $client, string $code): int
    {
        return (int) DB::table('sites_clients')->insertGetId([
            'societe_id' => $societe, 'client_id' => $client, 'code' => $code, 'nom' => 'Site '.$code,
        ]);
    }

    private function contrat(int $societe, int $client): int
    {
        return (int) DB::table('contrats_clients')->insertGetId([
            'societe_id' => $societe, 'client_id' => $client,
            'reference' => 'CTR015-'.$client, 'objet' => 'Contrat test', 'statut' => 'actif',
            'date_debut' => '2026-01-01', 'periodicite' => 'annuel',
            'montant_ht_previsionnel' => '100000.00',
        ]);
    }

    private function formulaireTicket(int $client, array $extra = []): array
    {
        return array_merge([
            'reference' => 'TK015-'.$client,
            'client_id' => $client,
            'type' => 'panne', 'priorite' => 'normale',
            'objet' => 'Panne de détecteur',
            'description' => 'Signal intermittent sans information sensible',
            'date_demande' => '2026-10-30',
        ], $extra);
    }

    private function ticket(int $societe, int $client, array $extra = []): int
    {
        return (int) DB::table('tickets_services')->insertGetId(array_merge([
            'societe_id' => $societe, 'client_id' => $client,
            'reference' => 'TK015-'.$client, 'type' => 'panne',
            'objet' => 'Panne', 'description' => 'Signal intermittent',
            'date_demande' => '2026-10-30', 'statut' => 'ouvert',
        ], $extra));
    }

    public function test_liste_vide_accessible(): void
    {
        $this->connecter();
        $this->get('/operations')->assertOk()->assertSee('Opérations');
    }

    public function test_creation_ticket_et_audit(): void
    {
        $client = $this->client($this->societeA, 'T015C1');
        $this->connecter();
        $this->post('/operations/tickets', $this->formulaireTicket($client))->assertRedirect();
        self::assertSame('ouvert', DB::table('tickets_services')->where('client_id', $client)->value('statut'));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'tickets_services')->count());
    }

    public function test_client_autre_societe_refuse(): void
    {
        $clientB = $this->client($this->societeB, 'T015C2');
        $this->connecter();
        $this->post('/operations/tickets', $this->formulaireTicket($clientB))->assertSessionHasErrors('client_id');
    }

    public function test_site_autre_client_refuse(): void
    {
        $clientA = $this->client($this->societeA, 'T015C3');
        $clientB = $this->client($this->societeA, 'T015C4');
        $site = $this->site($this->societeA, $clientB, 'S0154');
        $this->connecter();
        $this->post('/operations/tickets', $this->formulaireTicket($clientA, [
            'site_client_id' => $site,
        ]))->assertSessionHasErrors('site_client_id');
    }

    public function test_contrat_autre_client_refuse(): void
    {
        $clientA = $this->client($this->societeA, 'T015C5');
        $clientB = $this->client($this->societeA, 'T015C6');
        $contrat = $this->contrat($this->societeA, $clientB);
        $this->connecter();
        $this->post('/operations/tickets', $this->formulaireTicket($clientA, [
            'contrat_id' => $contrat,
        ]))->assertSessionHasErrors('contrat_id');
    }

    public function test_reclamation_autre_client_refuse(): void
    {
        $clientA = $this->client($this->societeA, 'T015C7');
        $clientB = $this->client($this->societeA, 'T015C8');
        $reclamation = (int) DB::table('reclamations')->insertGetId([
            'societe_id' => $this->societeA, 'client_id' => $clientB,
            'date_reclamation' => '2026-10-30', 'motif' => 'Panne',
        ]);
        $this->connecter();
        $this->post('/operations/tickets', $this->formulaireTicket($clientA, [
            'reclamation_id' => $reclamation,
        ]))->assertSessionHasErrors('reclamation_id');
    }

    public function test_tickets_autre_societe_inaccessibles(): void
    {
        $clientB = $this->client($this->societeB, 'T015C9');
        $ticket = $this->ticket($this->societeB, $clientB);
        $this->connecter();
        $this->get('/operations/tickets/'.$ticket)->assertNotFound();
        $this->patch('/operations/tickets/'.$ticket.'/statut', ['statut' => 'resolu'])->assertNotFound();
    }

    public function test_groupe_lecture_ne_peut_ecrire(): void
    {
        $clientA = $this->client($this->societeA, 'T015CA');
        $ticket = $this->ticket($this->societeA, $clientA);
        DB::table('users')->where('id', $this->direction->id)->update(['acces_groupe' => 'lecture']);
        $this->direction->refresh();
        $this->connecter();
        $this->get('/operations/tickets/'.$ticket)->assertOk();
        $this->post('/operations/tickets', $this->formulaireTicket($clientA))->assertForbidden();
    }

    public function test_planification_intervention_et_audit(): void
    {
        $client = $this->client($this->societeA, 'T015CB');
        $ticket = $this->ticket($this->societeA, $client);
        $this->connecter();
        $this->post('/operations/tickets/'.$ticket.'/interventions', [
            'date_prevue' => '2026-11-04T10:00',
        ])->assertRedirect();
        self::assertSame(1, DB::table('interventions_services')->where('ticket_id', $ticket)->count());
        self::assertSame('en_cours', DB::table('tickets_services')->where('id', $ticket)->value('statut'));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'interventions_services')->count());
    }

    public function test_intervenant_autre_societe_refuse(): void
    {
        $client = $this->client($this->societeA, 'T015CC');
        $ticket = $this->ticket($this->societeA, $client);
        $agentB = (int) DB::table('users')->insertGetId([
            'nom' => 'Agent B', 'email' => 'agent015@example.test',
            'password_hash' => password_hash('FortitudeTest015Agent!', PASSWORD_ARGON2ID),
            'acces_groupe' => 'aucun', 'actif' => 1,
        ]);
        DB::table('user_societes')->insert([
            'user_id' => $agentB, 'societe_id' => $this->societeB, 'role' => 'stock',
        ]);
        $this->connecter();
        $this->post('/operations/tickets/'.$ticket.'/interventions', [
            'date_prevue' => '2026-11-04T10:00', 'technicien_id' => $agentB,
        ])->assertSessionHasErrors('technicien_id');
    }

    public function test_compte_rendu_et_anti_double_cloture(): void
    {
        $client = $this->client($this->societeA, 'T015CD');
        $ticket = $this->ticket($this->societeA, $client, ['statut' => 'en_cours']);
        $intervention = (int) DB::table('interventions_services')->insertGetId([
            'societe_id' => $this->societeA, 'ticket_id' => $ticket,
            'date_prevue' => '2026-11-04 10:00:00', 'statut' => 'planifiee',
        ]);
        $donnees = ['date_realisation' => '2026-11-04T12:00',
            'compte_rendu' => 'Détecteur vérifié', 'resultat' => 'resolu'];
        $this->connecter();
        $this->patch('/operations/tickets/'.$ticket.'/interventions/'.$intervention.'/terminer', $donnees)
            ->assertRedirect();
        self::assertSame('terminee', DB::table('interventions_services')->where('id', $intervention)->value('statut'));
        $this->patch('/operations/tickets/'.$ticket.'/interventions/'.$intervention.'/terminer', $donnees)
            ->assertSessionHasErrors('intervention');
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'interventions_services')->count());
    }

    public function test_plan_maintenance_et_controle_client_site(): void
    {
        $clientA = $this->client($this->societeA, 'T015CE');
        $clientB = $this->client($this->societeA, 'T015CF');
        $siteB = $this->site($this->societeA, $clientB, 'S015B');
        $this->connecter();
        $form = ['client_id' => $clientA, 'site_client_id' => $siteB,
            'objet' => 'Vérification trimestrielle', 'periodicite' => 'trimestriel',
            'prochaine_visite' => '2026-11-15'];
        $this->post('/operations/maintenance', $form)->assertSessionHasErrors('site_client_id');
        $form['site_client_id'] = $this->site($this->societeA, $clientA, 'S015A');
        $this->post('/operations/maintenance', $form)->assertRedirect();
        self::assertSame(1, DB::table('plans_maintenance')->where('client_id', $clientA)->count());
    }

    public function test_statut_refuse_cloture_avec_intervention_planifiee(): void
    {
        $client = $this->client($this->societeA, 'T015CG');
        $ticket = $this->ticket($this->societeA, $client, ['statut' => 'resolu']);
        DB::table('interventions_services')->insert([
            'societe_id' => $this->societeA, 'ticket_id' => $ticket,
            'date_prevue' => '2026-11-04 10:00:00', 'statut' => 'planifiee',
        ]);
        $this->connecter();
        $this->patch('/operations/tickets/'.$ticket.'/statut', ['statut' => 'ferme'])
            ->assertSessionHasErrors('statut');
        self::assertSame('resolu', DB::table('tickets_services')->where('id', $ticket)->value('statut'));
    }

    public function test_aucune_ecriture_stock_finance(): void
    {
        $client = $this->client($this->societeA, 'T015CH');
        $this->connecter();
        $this->post('/operations/tickets', $this->formulaireTicket($client))->assertRedirect();
        $ticket = (int) DB::table('tickets_services')->where('client_id', $client)->value('id');
        $this->post('/operations/tickets/'.$ticket.'/interventions', [
            'date_prevue' => '2026-11-04T10:00',
        ])->assertRedirect();
        self::assertSame(0, DB::table('mouvements_stock')->where('societe_id', $this->societeA)->count());
        self::assertSame(0, DB::table('factures')->where('societe_id', $this->societeA)->count());
        self::assertSame(0, DB::table('proformas')->where('societe_id', $this->societeA)->count());
    }
}
