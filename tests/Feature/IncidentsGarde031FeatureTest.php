<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\SuiviOperations;
use App\Models\Agent030;
use App\Models\ExecutionRonde031;
use App\Models\Incident031;
use App\Models\PosteGarde030;
use App\Models\TicketService;
use App\Models\Vacation030;
use App\Services\AgentsGarde030;
use App\Services\IncidentsGarde031;
use App\Services\MandatsService024;
use App\Services\PostesGarde030;
use App\Services\RondesGarde031;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class IncidentsGarde031FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private IncidentsGarde031 $svc;
    private PosteGarde030 $poste;
    private PosteGarde030 $poste2;
    private Agent030 $a1;
    private int $contrat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('031');
        $this->svc = app(IncidentsGarde031::class);
        $this->connecter($this->direction, $this->a);
        $this->contrat = $this->nouveauContrat($this->a, $this->client);
        $postes = app(PostesGarde030::class);
        $this->poste = $postes->creer($this->direction, ['client_id' => $this->client, 'site_client_id' => $this->site, 'contrat_id' => $this->contrat, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2]);
        $this->poste2 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste B', 'type' => 'accueil', 'effectif_requis' => 1]);
        $this->a1 = app(AgentsGarde030::class)->creer($this->direction, ['matricule' => 'AG-1', 'nom' => 'Rakoto', 'prenom' => 'Jean', 'date_entree' => '2025-01-01']);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function donnees(array $sur = []): array
    {
        return $sur + ['poste_id' => $this->poste->id, 'survenu_le' => now()->subHour()->format('Y-m-d H:i:s'), 'type' => 'intrusion', 'gravite' => 'mineure',
            'description' => 'Portail forcé pendant la ronde de nuit.'];
    }

    private function declarer(array $sur = [], $acteur = null): Incident031
    {
        $acteur ??= $this->stock;
        $this->connecter($acteur, $this->a);
        return $this->svc->declarer($acteur, $this->donnees($sur));
    }

    // ---------------------------------------------------------------- déclaration

    public function test_declaration_et_audit(): void
    {
        $i = $this->declarer(['mesures_prises' => 'Alerte donnée au responsable.']);
        self::assertSame(['ouvert', 'intrusion', 'mineure', $this->poste->id, $this->stock->id, $this->a], [$i->statut, $i->type, $i->gravite, (int) $i->poste_id, (int) $i->declare_par, (int) $i->societe_id]);
        self::assertNull($i->clos_le);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'incidents_031')->where('row_id', $i->id)->where('action', 'create')->count());
    }

    public function test_validations_de_la_declaration(): void
    {
        $this->connecter($this->directionB, $this->b);
        $posteB = app(PostesGarde030::class)->creer($this->directionB, ['client_id' => $this->nouveauClient($this->b), 'nom' => 'Poste B2', 'type' => 'gardiennage', 'effectif_requis' => 1]);
        $this->connecter($this->direction, $this->a);
        $debutV = now()->subDays(3)->setTime(8, 0);
        $v = Vacation030::query()->create(['poste_id' => $this->poste->id, 'agent_id' => $this->a1->id, 'debut' => $debutV->format('Y-m-d H:i:s'), 'fin' => $debutV->copy()->addHours(8)->format('Y-m-d H:i:s'),
            'statut' => 'terminee', 'arrivee_le' => $debutV->format('Y-m-d H:i:s'), 'depart_le' => $debutV->copy()->addHours(8)->format('Y-m-d H:i:s')]);
        $vAutre = Vacation030::query()->create(['poste_id' => $this->poste2->id, 'agent_id' => $this->a1->id, 'debut' => $debutV->format('Y-m-d H:i:s'), 'fin' => $debutV->copy()->addHours(8)->format('Y-m-d H:i:s'), 'statut' => 'planifiee']);
        $c = fn (array $sur) => fn () => $this->svc->declarer($this->stock, $this->donnees($sur));
        $this->connecter($this->stock, $this->a);
        $this->refus($c(['poste_id' => 999999999]), 'poste_id', 'poste inconnu');
        $this->refus($c(['poste_id' => $posteB->id]), 'poste_id', 'poste d’une autre société');
        $this->refus($c(['survenu_le' => 'hier']), 'survenu_le', 'date invalide');
        $this->refus($c(['survenu_le' => now()->addHours(2)->format('Y-m-d H:i:s')]), 'survenu_le', 'dans le futur');
        $this->refus($c(['survenu_le' => now()->subDays(61)->format('Y-m-d H:i:s')]), 'survenu_le', 'plus de 60 jours');
        $this->refus($c(['type' => 'ovni']), 'type', 'type inconnu');
        $this->refus($c(['gravite' => 'enorme']), 'gravite', 'gravité inconnue');
        $this->refus($c(['description' => 'oups']), 'description', 'description courte');
        $this->refus($c(['description' => str_repeat('d', 2001)]), 'description', 'description longue');
        $this->refus($c(['mesures_prises' => str_repeat('m', 2001)]), 'mesures_prises', 'mesures longues');
        $this->refus($c(['vacation_id' => 999999999]), 'vacation_id', 'vacation inconnue');
        $this->refus($c(['vacation_id' => $vAutre->id]), 'vacation_id', 'vacation d’un autre poste');
        $this->refus($c(['vacation_id' => $v->id]), 'survenu_le', 'incident hors de la vacation');
        $this->refus($c(['vacation_id' => $v->id, 'survenu_le' => $debutV->copy()->subHours(3)->format('Y-m-d H:i:s')]), 'survenu_le', 'trois heures avant la vacation');
        $this->refus($c(['agent_id' => 999999999]), 'agent_id', 'agent inconnu');
        $this->refus($c(['execution_id' => 999999999]), 'execution_id', 'ronde inconnue');
        self::assertSame(0, Incident031::query()->count(), 'aucun incident après les refus');
        $dans = $this->svc->declarer($this->stock, $this->donnees(['vacation_id' => $v->id, 'survenu_le' => $debutV->copy()->subHours(2)->format('Y-m-d H:i:s')]));
        self::assertSame([(int) $v->id, (int) $this->a1->id], [(int) $dans->vacation_id, (int) $dans->agent_id], 'à 2 h près du début : admis ; l’agent est déduit de la vacation');
        $apres = $this->svc->declarer($this->stock, $this->donnees(['vacation_id' => $v->id, 'survenu_le' => $debutV->copy()->addHours(10)->format('Y-m-d H:i:s')]));
        self::assertNotNull($apres->id);
    }

    public function test_une_ronde_ne_se_lie_quau_meme_poste(): void
    {
        $this->connecter($this->direction, $this->a);
        $ronde = app(RondesGarde031::class)->creer($this->direction, ['poste_id' => $this->poste2->id, 'nom' => 'Ronde B', 'frequence_min' => 60, 'points' => 'Hall']);
        $e = ExecutionRonde031::query()->create(['ronde_id' => $ronde->id, 'debut' => now()->subHours(2)->format('Y-m-d H:i:s'), 'fin' => now()->subHour()->format('Y-m-d H:i:s'), 'statut' => 'complete',
            'nb_points' => 1, 'nb_ok' => 1, 'nb_anomalies' => 0, 'nb_non_visites' => 0]);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->svc->declarer($this->stock, $this->donnees(['execution_id' => $e->id])), 'execution_id', 'ronde d’un autre poste');
        $i = $this->svc->declarer($this->stock, $this->donnees(['poste_id' => $this->poste2->id, 'execution_id' => $e->id]));
        self::assertSame((int) $e->id, (int) $i->execution_id);
        self::assertSame('Ronde B', (string) DB::table('rondes_031')->where('id', $ronde->id)->value('nom'));
    }

    // ---------------------------------------------------------------- mesures et statuts

    public function test_mesures_horodatees_jamais_ecrasees(): void
    {
        $i = $this->declarer(['mesures_prises' => null]);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->svc->ajouterMesure($this->stock, (int) $i->id, 'ok'), 'mesure', 'mesure courte');
        $this->refus(fn () => $this->svc->ajouterMesure($this->stock, (int) $i->id, str_repeat('m', 1001)), 'mesure', 'mesure longue');
        $this->svc->ajouterMesure($this->stock, (int) $i->id, 'Responsable prévenu.');
        $m = $this->svc->ajouterMesure($this->stock, (int) $i->id, 'Patrouille envoyée.');
        $lignes = explode("\n", (string) $m->mesures_prises);
        self::assertCount(2, $lignes);
        self::assertMatchesRegularExpression('/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2} Compte de test 028\] Responsable prévenu\.$/', $lignes[0]);
        self::assertStringEndsWith('Patrouille envoyée.', $lignes[1]);
        $this->svc->changerStatut($this->stock, (int) $i->id, 'clos');
        $this->refus(fn () => $this->svc->ajouterMesure($this->stock, (int) $i->id, 'Trop tard.'), 'statut', 'incident clos');
    }

    public function test_transitions_et_obligation_de_mesures_pour_clore(): void
    {
        $i = $this->declarer(['mesures_prises' => null]);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->svc->changerStatut($this->stock, (int) $i->id, 'inconnu'), 'statut', 'statut inconnu');
        $this->refus(fn () => $this->svc->changerStatut($this->stock, (int) $i->id, 'ouvert'), 'statut', 'déjà ouvert');
        self::assertSame('suivi', $this->svc->changerStatut($this->stock, (int) $i->id, 'suivi')->statut);
        $this->refus(fn () => $this->svc->changerStatut($this->stock, (int) $i->id, 'clos'), 'mesure', 'clôture sans mesure');
        $this->refus(fn () => $this->svc->changerStatut($this->stock, (int) $i->id, 'clos', 'ok'), 'mesure', 'mesure trop courte');
        self::assertNull($i->fresh()->clos_le);
        $c = $this->svc->changerStatut($this->stock, (int) $i->id, 'clos', 'Porte remplacée, rapport transmis.');
        self::assertSame('clos', $c->statut);
        self::assertNotNull($c->clos_le);
        self::assertStringContainsString('Porte remplacée', (string) $c->mesures_prises);
        $r = $this->svc->changerStatut($this->stock, (int) $i->id, 'ouvert');
        self::assertSame(['ouvert', null], [$r->statut, $r->clos_le], 'réouverture : date de clôture effacée (incident mineur)');
        $avecMesure = $this->declarer(['mesures_prises' => 'Déjà traité.']);
        self::assertSame('clos', $this->svc->changerStatut($this->stock, (int) $avecMesure->id, 'clos')->statut, 'des mesures déjà enregistrées suffisent');
        self::assertSame(6, DB::table('audit_log')->where('table_name', 'incidents_031')->count(), 'premier incident : création, suivi, clôture, réouverture ; second : création, clôture');
    }

    public function test_clore_ou_rouvrir_un_incident_grave_est_reserve_a_la_direction(): void
    {
        $this->connecter($this->stock, $this->a);
        foreach (['majeure', 'critique'] as $gravite) {
            $i = $this->declarer(['gravite' => $gravite, 'mesures_prises' => 'Mesures initiales.']);
            $this->connecter($this->stock, $this->a);
            try {
                $this->svc->changerStatut($this->stock, (int) $i->id, 'clos');
                self::fail('403 attendu : '.$gravite);
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
            self::assertSame('suivi', $this->svc->changerStatut($this->stock, (int) $i->id, 'suivi')->statut, 'le suivi reste ouvert au stock');
            $this->connecter($this->direction, $this->a);
            self::assertSame('clos', $this->svc->changerStatut($this->direction, (int) $i->id, 'clos')->statut);
            $this->connecter($this->stock, $this->a);
            try {
                $this->svc->changerStatut($this->stock, (int) $i->id, 'ouvert');
                self::fail('403 attendu pour la réouverture : '.$gravite);
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
            $this->connecter($this->direction, $this->a);
            self::assertSame('ouvert', $this->svc->changerStatut($this->direction, (int) $i->id, 'ouvert')->statut);
        }
    }

    // ---------------------------------------------------------------- ticket d'intervention

    public function test_ouverture_dun_ticket_avec_priorite_selon_la_gravite(): void
    {
        foreach (['critique' => 'urgente', 'majeure' => 'haute', 'mineure' => 'normale'] as $gravite => $priorite) {
            $i = $this->declarer(['gravite' => $gravite, 'type' => 'degradation']);
            $this->connecter($this->stock, $this->a);
            $maj = $this->svc->ouvrirTicket($this->stock, (int) $i->id);
            $t = TicketService::query()->findOrFail($maj->ticket_id);
            self::assertSame(['INC-'.$i->id, 'autre', $priorite, $this->client, $this->site, $this->contrat, 'suivi'],
                [$t->reference, $t->type, $t->priorite, (int) $t->client_id, (int) $t->site_client_id, (int) $t->contrat_id, $maj->statut], $gravite);
            self::assertStringContainsString('Poste principal', $t->objet);
            self::assertStringContainsString('Dégradation', $t->objet);
            self::assertStringContainsString('Portail forcé', $t->description);
        }
        self::assertSame(3, Incident031::query()->whereNotNull('ticket_id')->count());
    }

    public function test_un_seul_ticket_par_incident_et_cas_refuses(): void
    {
        $i = $this->declarer();
        $this->connecter($this->stock, $this->a);
        $this->svc->ouvrirTicket($this->stock, (int) $i->id);
        try {
            $this->svc->ouvrirTicket($this->stock, (int) $i->id);
            self::fail('Refus attendu : second ticket');
        } catch (\Illuminate\Validation\ValidationException $e) {
            self::assertStringContainsString('déjà ouvert pour cet incident', $e->errors()['ticket'][0], 'refus par le garde-fou « un ticket par incident », pas par la collision de référence');
        }
        self::assertSame(1, TicketService::query()->count());
        $clos = $this->declarer(['mesures_prises' => 'Traité.']);
        $this->connecter($this->stock, $this->a);
        $this->svc->changerStatut($this->stock, (int) $clos->id, 'clos');
        $this->refus(fn () => $this->svc->ouvrirTicket($this->stock, (int) $clos->id), 'ticket', 'incident clos');
        $pris = $this->declarer();
        $this->connecter($this->direction, $this->a);
        app(SuiviOperations::class)->creerTicket(['client_id' => $this->client, 'site_client_id' => null, 'reference' => 'INC-'.$pris->id, 'type' => 'autre', 'priorite' => 'normale',
            'objet' => 'Ticket existant', 'description' => 'x', 'date_demande' => now()->toDateString()]);
        $this->refus(fn () => $this->svc->ouvrirTicket($this->direction, (int) $pris->id), 'ticket', 'référence déjà utilisée');
        self::assertNull($pris->fresh()->ticket_id);
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $autre = $this->declarer();
        foreach ([$this->comptable, $this->lecteurGroupe, $intervenant] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->svc->ouvrirTicket($interdit, (int) $autre->id);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    // ---------------------------------------------------------------- liste, détail, droits, SQL

    public function test_liste_filtres_et_ordre_de_gravite(): void
    {
        $a = $this->declarer(['gravite' => 'mineure', 'survenu_le' => now()->subDays(5)->format('Y-m-d H:i:s'), 'type' => 'vol']);
        $b = $this->declarer(['gravite' => 'critique', 'survenu_le' => now()->subDays(4)->format('Y-m-d H:i:s'), 'type' => 'incendie']);
        $c = $this->declarer(['gravite' => 'majeure', 'survenu_le' => now()->subDays(3)->format('Y-m-d H:i:s'), 'poste_id' => $this->poste2->id, 'type' => 'alarme']);
        $d = $this->declarer(['gravite' => 'critique', 'survenu_le' => now()->subDays(2)->format('Y-m-d H:i:s'), 'mesures_prises' => 'Traité.']);
        $this->connecter($this->direction, $this->a);
        $this->svc->changerStatut($this->direction, (int) $d->id, 'clos');
        $ids = fn (array $f) => $this->svc->liste($f)->pluck('id')->map(fn ($x) => (int) $x)->all();
        self::assertSame([(int) $b->id, (int) $c->id, (int) $a->id, (int) $d->id], $ids([]), 'ouverts d’abord, du plus grave au moins grave, puis clos');
        self::assertSame([(int) $b->id], $ids(['gravite' => 'critique', 'statut' => 'ouvert']));
        self::assertSame([(int) $d->id], $ids(['statut' => 'clos']));
        self::assertSame([(int) $c->id], $ids(['poste_id' => $this->poste2->id]));
        self::assertSame([(int) $a->id], $ids(['type' => 'vol']));
        self::assertSame([(int) $c->id], $ids(['du' => now()->subDays(3)->toDateString(), 'au' => now()->subDays(3)->toDateString()]));
        $detail = $this->svc->detail((int) $c->id);
        self::assertSame(['Poste B', 'Hôtel Soleil'], [$detail->poste_nom, $detail->client_nom]);
    }

    public function test_isolation_et_contraintes_sql(): void
    {
        $i = $this->declarer();
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, Incident031::query()->count());
        foreach ([fn () => $this->svc->detail((int) $i->id), fn () => $this->svc->changerStatut($this->directionB, (int) $i->id, 'suivi'),
            fn () => $this->svc->ajouterMesure($this->directionB, (int) $i->id, 'Intrusion'), fn () => $this->svc->ouvrirTicket($this->directionB, (int) $i->id)] as $action) {
            try {
                $action();
                self::fail('404 attendu');
            } catch (ModelNotFoundException|HttpException $e) {
                self::assertTrue($e instanceof ModelNotFoundException || $e->getStatusCode() === 403);
            }
        }
        $base = ['societe_id' => $this->a, 'poste_id' => $this->poste->id, 'survenu_le' => now()->subHour()->format('Y-m-d H:i:s'), 'type' => 'vol', 'gravite' => 'mineure', 'description' => 'Test', 'created_at' => now(), 'updated_at' => now()];
        $cas = ['clos sans date de clôture' => ['statut' => 'clos'] + $base, 'date de clôture sur un incident ouvert' => ['statut' => 'ouvert', 'clos_le' => now()->format('Y-m-d H:i:s')] + $base,
            'gravité hors liste' => ['gravite' => 'grave'] + $base];
        foreach ($cas as $nom => $ligne) {
            try {
                DB::table('incidents_031')->insert($ligne);
                self::fail('Contrainte attendue : '.$nom);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
        $this->connecter($this->direction, $this->a);
        $ticket = app(SuiviOperations::class)->creerTicket(['client_id' => $this->client, 'site_client_id' => null, 'reference' => 'TK-UN', 'type' => 'autre', 'priorite' => 'normale', 'objet' => 'x', 'description' => 'x', 'date_demande' => now()->toDateString()]);
        DB::table('incidents_031')->where('id', $i->id)->update(['ticket_id' => $ticket->id]);
        try {
            DB::table('incidents_031')->insert(['ticket_id' => $ticket->id] + $base);
            self::fail('Contrainte attendue : un ticket ne sert qu’à un incident');
        } catch (QueryException) {
            self::addToAssertionCount(1);
        }
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_des_incidents(): void
    {
        $corps = $this->donnees(['description' => '<script>alert(1)</script> forçage du portail', 'survenu_le' => now()->subHour()->format('Y-m-d\TH:i')]);
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents')->assertOk()->assertSee('Main courante')->assertSee('Déclarer un incident');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents', ['description' => 'x'] + $corps)->assertSessionHasErrors('description');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents', ['gravite' => 'critique'] + $corps)->assertRedirect()->assertSessionHas('succes');
        $i = Incident031::query()->firstOrFail();
        $page = $this->http($this->stock, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertOk();
        $page->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)->assertSee('Critique')->assertSee('Ouvrir un ticket d’intervention');
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents?gravite=critique')->assertOk()->assertSee('Critique');
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents?gravite=enorme')->assertSessionHasErrors('gravite');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents/'.$i->id.'/mesure', ['mesure' => 'x'])->assertSessionHasErrors('mesure');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents/'.$i->id.'/mesure', ['mesure' => 'Responsable prévenu à 22 h.'])->assertRedirect('/operations/garde/incidents/'.$i->id);
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertOk()->assertSee('Responsable prévenu à 22 h.');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents/'.$i->id.'/ticket')->assertRedirect('/operations/garde/incidents/'.$i->id);
        self::assertSame('suivi', $i->fresh()->statut);
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertOk()->assertSee('INC-'.$i->id)->assertDontSee('Ouvrir un ticket d’intervention');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents/'.$i->id.'/ticket')->assertSessionHasErrors('ticket');
        $this->http($this->stock, $this->a)->post('/operations/garde/incidents/'.$i->id.'/statut', ['statut' => 'clos'])->assertForbidden();
        $this->http($this->direction, $this->a)->post('/operations/garde/incidents/'.$i->id.'/statut', ['statut' => 'clos'])->assertRedirect('/operations/garde/incidents/'.$i->id);
        self::assertSame('clos', $i->fresh()->statut);
        $this->http($this->direction, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertOk()->assertSee('clos le');

        $this->http($this->comptable, $this->a)->get('/operations/garde/incidents')->assertOk()->assertDontSee('Déclarer un incident');
        $this->http($this->comptable, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertOk()->assertDontSee('Suivi');
        $this->http($this->comptable, $this->a)->post('/operations/garde/incidents', $corps)->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post('/operations/garde/incidents/'.$i->id.'/mesure', ['mesure' => 'Sans droit'])->assertForbidden();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $this->http($intervenant, $this->a)->get('/operations/garde/incidents')->assertForbidden();
        $this->http($intervenant, $this->a)->get('/operations/garde/incidents/'.$i->id)->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/operations/garde/incidents/'.$i->id)->assertNotFound();
        $this->http($this->directionB, $this->b)->post('/operations/garde/incidents/'.$i->id.'/statut', ['statut' => 'ouvert'])->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/operations/garde/incidents')->assertOk()->assertDontSee('forçage');
    }
}
