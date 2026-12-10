<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\SuiviOperations;
use App\Models\InterventionService;
use App\Models\PlanMaintenance;
use App\Models\TicketService;
use App\Services\MaintenancePreventive028;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class MaintenancePreventive028FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private MaintenancePreventive028 $prev;
    private int $technicien;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('028');
        $this->prev = app(MaintenancePreventive028::class);
        $this->technicien = $this->membre('stock', $this->a)->id;
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function demain(): string
    {
        return now()->addDay()->format('Y-m-d').' 09:00:00';
    }

    /** @return list<int> identifiants des plans à planifier */
    private function dus(): array
    {
        return array_map(static fn ($p) => (int) $p->id, $this->prev->aPlanifier()->get()->all());
    }

    // ---------------------------------------------------------------- liste calculée

    public function test_selection_des_visites_a_planifier(): void
    {
        $proche = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(10)->toDateString()]);
        $limite = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(14)->toDateString()]);
        $loin = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(15)->toDateString()]);
        $retard = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->subDays(5)->toDateString()]);
        $court = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(5)->toDateString(), 'preavis_jours' => 3]);
        $suspendu = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(2)->toDateString(), 'actif' => 0]);
        $contratActif = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(3)->toDateString(), 'contrat_id' => $this->nouveauContrat($this->a, $this->client, 'actif')]);
        $contratSuspendu = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(3)->toDateString(), 'contrat_id' => $this->nouveauContrat($this->a, $this->client, 'suspendu')]);
        $autreSociete = $this->nouveauPlan($this->b, ['prochaine_visite' => now()->addDays(3)->toDateString(), 'client_id' => $this->nouveauClient($this->b),
            'site_client_id' => $this->nouveauSite($this->b, DB::table('clients')->where('societe_id', $this->b)->value('id'))]);
        $this->connecter($this->direction, $this->a);
        $attendus = [$proche, $limite, $retard, $contratActif];
        $dus = $this->dus();
        sort($dus);
        sort($attendus);
        self::assertSame($attendus, $dus);
        foreach ([$loin, $court, $suspendu, $contratSuspendu, $autreSociete] as $absent) {
            self::assertNotContains($absent, $dus, 'plan '.$absent);
        }
        $retards = array_map(static fn ($p) => (bool) $p->en_retard, $this->prev->aPlanifier()->get()->keyBy('id')->all());
        self::assertTrue($retards[$retard]);
        self::assertFalse($retards[$proche]);
    }

    // ---------------------------------------------------------------- génération

    public function test_generation_cree_ticket_et_intervention_une_seule_fois_par_echeance(): void
    {
        $contrat = $this->nouveauContrat($this->a, $this->client);
        $echeance = now()->addDays(8)->toDateString();
        $plan = $this->nouveauPlan($this->a, ['prochaine_visite' => $echeance, 'contrat_id' => $contrat, 'duree_visite_min' => 120]);
        $this->connecter($this->direction, $this->a);
        $ticket = $this->prev->generer($this->direction, $plan, ['date_prevue' => $this->demain(), 'technicien_id' => $this->technicien]);
        $t = TicketService::query()->findOrFail($ticket->id);
        self::assertSame(['PM-'.$plan.'-'.str_replace('-', '', $echeance), 'maintenance', 'normale', $this->client, $this->site, $contrat, 'en_cours'],
            [$t->reference, $t->type, $t->priorite, (int) $t->client_id, (int) $t->site_client_id, (int) $t->contrat_id, $t->statut]);
        self::assertStringContainsString('Visite préventive', $t->objet);
        $i = InterventionService::query()->where('ticket_id', $t->id)->firstOrFail();
        self::assertSame([$this->technicien, 'planifiee', 120, $this->demain()], [(int) $i->technicien_id, $i->statut, (int) $i->duree_prevue_min, (string) $i->date_prevue]);
        $v = DB::table('visites_maintenance_028')->where('plan_id', $plan)->first();
        self::assertSame([$echeance, 'planifiee', (int) $t->id], [$v->echeance, $v->statut, (int) $v->ticket_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'visites_maintenance_028')->where('row_id', $v->id)->count());
        self::assertNotContains($plan, $this->dus(), 'la visite générée sort de la liste');
        $this->refus(fn () => $this->prev->generer($this->direction, $plan, ['date_prevue' => $this->demain()]), 'plan', 'double génération pour la même échéance');
        self::assertSame(1, TicketService::query()->where('type', 'maintenance')->count());
    }

    public function test_refus_de_generation(): void
    {
        $plan = $this->nouveauPlan($this->a);
        $this->connecter($this->direction, $this->a);
        $g = fn (array $d, ?int $p = null) => fn () => $this->prev->generer($this->direction, $p ?? $plan, $d + ['date_prevue' => $this->demain()]);
        $this->refus($g(['date_prevue' => now()->subDay()->format('Y-m-d H:i:s')]), 'date_prevue', 'dans le passé');
        $this->refus($g(['date_prevue' => 'demain']), 'date_prevue', 'date invalide');
        $this->refus($g(['technicien_id' => $this->membre('stock', $this->b)->id]), 'technicien_id', 'technicien d’une autre société');
        $this->refus($g([], $this->nouveauPlan($this->a, ['actif' => 0])), 'plan', 'plan suspendu');
        $this->refus($g([], $this->nouveauPlan($this->a, ['contrat_id' => $this->nouveauContrat($this->a, $this->client, 'clos')])), 'plan', 'contrat non actif');
        self::assertSame(0, TicketService::query()->where('type', 'maintenance')->count(), 'aucun effet partiel');
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->prev->generer($interdit, $plan, ['date_prevue' => $this->demain()]);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_generation_groupee(): void
    {
        $tech = $this->technicien;
        $a = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(2)->toDateString(), 'technicien_defaut_id' => $tech]);
        $b = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->subDays(3)->toDateString()]);
        $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(40)->toDateString()]);
        $this->connecter($this->direction, $this->a);
        $r = $this->prev->genererToutes($this->direction);
        self::assertSame([2, []], [$r['generees'], $r['echecs']]);
        $dates = DB::table('interventions_services as i')->join('visites_maintenance_028 as v', 'v.ticket_id', '=', 'i.ticket_id')->orderBy('v.plan_id')->get(['v.plan_id', 'i.date_prevue', 'i.technicien_id']);
        self::assertSame([$a, $b], $dates->pluck('plan_id')->map(fn ($v) => (int) $v)->all());
        self::assertSame($this->demain(), $dates[1]->date_prevue, 'visite en retard : planifiée dès le lendemain, 9 h');
        self::assertSame(now()->addDays(2)->format('Y-m-d').' 09:00:00', $dates[0]->date_prevue);
        self::assertSame([$tech, null], [(int) $dates[0]->technicien_id, $dates[1]->technicien_id === null ? null : (int) $dates[1]->technicien_id]);
        self::assertSame(['generees' => 0, 'echecs' => []], $this->prev->genererToutes($this->direction), 'idempotent');
    }

    // ---------------------------------------------------------------- avancement automatique du plan

    private function generee(int $plan): array
    {
        $ticket = $this->prev->generer($this->direction, $plan, ['date_prevue' => $this->demain(), 'technicien_id' => $this->technicien]);
        return [$ticket, InterventionService::query()->where('ticket_id', $ticket->id)->firstOrFail()];
    }

    public function test_la_realisation_fait_avancer_le_plan_quel_que_soit_lecran(): void
    {
        $echeance = now()->addDays(5)->toDateString();
        $plan = $this->nouveauPlan($this->a, ['prochaine_visite' => $echeance, 'periodicite' => 'trimestriel']);
        $this->connecter($this->direction, $this->a);
        [$ticket, $intervention] = $this->generee($plan);
        // Clôture « simple » historique : l'observateur fait le reste.
        app(SuiviOperations::class)->terminerIntervention($ticket, $intervention, ['date_realisation' => now()->format('Y-m-d H:i:s'), 'compte_rendu' => 'Visite effectuée', 'resultat' => 'resolu']);
        $v = DB::table('visites_maintenance_028')->where('plan_id', $plan)->first();
        self::assertSame(['realisee', now()->toDateString()], [$v->statut, $v->realisee_le]);
        self::assertSame(MaintenancePreventive028::suivante($echeance, 'trimestriel', now()->toDateString()), PlanMaintenance::query()->find($plan)->prochaine_visite);
        self::assertSame(\Carbon\CarbonImmutable::parse($echeance)->addMonthsNoOverflow(3)->toDateString(), PlanMaintenance::query()->find($plan)->prochaine_visite);
        $audit = DB::table('audit_log')->where('table_name', 'plans_maintenance')->where('row_id', $plan)->where('action', 'update')->latest('id')->value('apres');
        self::assertSame('réalisée', json_decode((string) $audit, true)['visite']);
        self::assertNotContains($plan, $this->dus(), 'la nouvelle échéance est hors préavis');
    }

    public function test_visite_realisee_en_retard_saute_les_cycles_manques(): void
    {
        $echeance = now()->subDays(100)->toDateString();
        $plan = $this->nouveauPlan($this->a, ['prochaine_visite' => $echeance, 'periodicite' => 'mensuel']);
        $this->connecter($this->direction, $this->a);
        [$ticket, $intervention] = $this->generee($plan);
        app(SuiviOperations::class)->terminerIntervention($ticket, $intervention, ['date_realisation' => now()->format('Y-m-d H:i:s'), 'compte_rendu' => 'Visite en retard', 'resultat' => 'resolu']);
        $prochaine = PlanMaintenance::query()->find($plan)->prochaine_visite;
        self::assertGreaterThan(now()->toDateString(), (string) $prochaine);
        self::assertLessThanOrEqual(now()->addMonth()->toDateString(), (string) $prochaine);
    }

    public function test_une_echeance_modifiee_a_la_main_nest_pas_ecrasee(): void
    {
        $echeance = now()->addDays(5)->toDateString();
        $plan = $this->nouveauPlan($this->a, ['prochaine_visite' => $echeance]);
        $this->connecter($this->direction, $this->a);
        [$ticket, $intervention] = $this->generee($plan);
        $manuelle = now()->addMonths(2)->toDateString();
        DB::table('plans_maintenance')->where('id', $plan)->update(['prochaine_visite' => $manuelle]);
        app(SuiviOperations::class)->terminerIntervention($ticket, $intervention, ['date_realisation' => now()->format('Y-m-d H:i:s'), 'compte_rendu' => 'Visite effectuée', 'resultat' => 'resolu']);
        self::assertSame($manuelle, PlanMaintenance::query()->find($plan)->prochaine_visite);
        self::assertSame('realisee', DB::table('visites_maintenance_028')->where('plan_id', $plan)->value('statut'));
    }

    public function test_une_intervention_ordinaire_ne_touche_a_aucun_plan(): void
    {
        $plan = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(5)->toDateString()]);
        [$ticket, $intervention] = $this->ticketAvecIntervention($this->direction, $this->a);
        app(SuiviOperations::class)->terminerIntervention($ticket, $intervention, ['date_realisation' => now()->format('Y-m-d H:i:s'), 'compte_rendu' => 'Dépannage', 'resultat' => 'resolu']);
        self::assertSame(now()->addDays(5)->toDateString(), PlanMaintenance::query()->find($plan)->prochaine_visite);
        self::assertSame(0, DB::table('visites_maintenance_028')->count());
    }

    public function test_ticket_de_visite_clos_sans_intervention_annule_la_visite_et_avance_le_plan(): void
    {
        $echeance = now()->addDays(5)->toDateString();
        $plan = $this->nouveauPlan($this->a, ['prochaine_visite' => $echeance, 'periodicite' => 'mensuel']);
        $this->connecter($this->direction, $this->a);
        [$ticket, $intervention] = $this->generee($plan);
        $intervention->forceFill(['statut' => 'annulee'])->save();
        self::assertSame('planifiee', DB::table('visites_maintenance_028')->where('plan_id', $plan)->value('statut'), 'une intervention annulée ne clôt pas la visite');
        $ticket->forceFill(['statut' => 'resolu'])->save();
        self::assertSame('annulee', DB::table('visites_maintenance_028')->where('plan_id', $plan)->value('statut'));
        self::assertGreaterThan(now()->toDateString(), (string) PlanMaintenance::query()->find($plan)->prochaine_visite);
        self::assertGreaterThan($echeance, (string) PlanMaintenance::query()->find($plan)->prochaine_visite);
    }

    // ---------------------------------------------------------------- gestion des plans

    public function test_modification_et_suspension_des_plans(): void
    {
        $plan = $this->nouveauPlan($this->a);
        $this->connecter($this->direction, $this->a);
        $ok = ['objet' => 'Contrôle annuel', 'periodicite' => 'annuel', 'prochaine_visite' => now()->addDays(30)->toDateString(), 'preavis_jours' => 21, 'duree_visite_min' => 150, 'technicien_defaut_id' => $this->technicien];
        $m = fn (array $d) => fn () => $this->prev->modifierPlan($this->direction, $plan, $d + $ok);
        $this->refus($m(['objet' => ' ']), 'objet', 'objet vide');
        $this->refus($m(['periodicite' => 'hebdomadaire']), 'periodicite', 'périodicité');
        $this->refus($m(['prochaine_visite' => '2026-02-31']), 'prochaine_visite', 'date');
        $this->refus($m(['preavis_jours' => 91]), 'preavis_jours', 'préavis');
        $this->refus($m(['duree_visite_min' => 10]), 'duree_visite_min', 'durée courte');
        $this->refus($m(['duree_visite_min' => 721]), 'duree_visite_min', 'durée longue');
        $this->refus($m(['technicien_defaut_id' => $this->membre('stock', $this->b)->id]), 'technicien_defaut_id', 'technicien d’une autre société');
        $p = $this->prev->modifierPlan($this->direction, $plan, $ok);
        self::assertSame(['Contrôle annuel', 'annuel', 21, 150, $this->technicien, $this->client, $this->site],
            [$p->objet, $p->periodicite, (int) $p->preavis_jours, (int) $p->duree_visite_min, (int) $p->technicien_defaut_id, (int) $p->client_id, (int) $p->site_client_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'plans_maintenance')->where('row_id', $plan)->where('action', 'update')->count());
        $this->prev->modifierPlan($this->direction, $plan, $ok);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'plans_maintenance')->where('row_id', $plan)->where('action', 'update')->count(), 'sans changement : pas d’audit');

        $this->prev->basculer($this->direction, $plan, false);
        $this->prev->basculer($this->direction, $plan, false);
        self::assertSame(0, (int) PlanMaintenance::query()->find($plan)->actif);
        self::assertNotContains($plan, $this->dus());
        $this->prev->basculer($this->direction, $plan, true);
        self::assertSame(1, (int) PlanMaintenance::query()->find($plan)->actif);
        self::assertSame(3, DB::table('audit_log')->where('table_name', 'plans_maintenance')->where('row_id', $plan)->where('action', 'update')->count());
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_du_preventif(): void
    {
        $plan = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(4)->toDateString()]);
        $autre = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(6)->toDateString(), 'objet' => 'Second plan']);
        $this->http($this->direction, $this->a)->get('/operations/preventif')->assertOk()->assertSee('Visites à planifier (2)')->assertSee('Contrôle semestriel');
        $this->http($this->direction, $this->a)->get('/operations/preventif/plans/'.$plan.'/modifier')->assertOk()->assertSee('Modifier le plan');
        $this->http($this->direction, $this->a)->put('/operations/preventif/plans/'.$plan, ['objet' => '', 'periodicite' => 'annuel', 'prochaine_visite' => now()->toDateString(), 'preavis_jours' => 10, 'duree_visite_min' => 60])->assertSessionHasErrors('objet');
        $this->http($this->direction, $this->a)->put('/operations/preventif/plans/'.$plan, ['objet' => 'Plan renommé', 'periodicite' => 'annuel', 'prochaine_visite' => now()->addDays(4)->toDateString(), 'preavis_jours' => 10, 'duree_visite_min' => 60])->assertRedirect('/operations/preventif');
        self::assertSame('Plan renommé', PlanMaintenance::query()->find($plan)->objet);
        $r = $this->http($this->direction, $this->a)->post('/operations/preventif/plans/'.$plan.'/generer', ['date_prevue' => now()->addDay()->format('Y-m-d\T09:00'), 'technicien_id' => $this->technicien]);
        $ticket = TicketService::query()->where('type', 'maintenance')->firstOrFail();
        $r->assertRedirect('/operations/tickets/'.$ticket->id);
        $this->http($this->direction, $this->a)->get('/operations/tickets/'.$ticket->id)->assertOk()->assertSee('Visite préventive');
        $this->http($this->direction, $this->a)->post('/operations/preventif/plans/'.$plan.'/generer', ['date_prevue' => now()->addDay()->format('Y-m-d\T09:00')])->assertSessionHasErrors('plan');
        $this->http($this->direction, $this->a)->get('/operations/preventif')->assertOk()->assertSee('Visites à planifier (1)')->assertSee($ticket->reference);
        $this->http($this->direction, $this->a)->post('/operations/preventif/generer-tout')->assertRedirect('/operations/preventif');
        self::assertSame(2, TicketService::query()->where('type', 'maintenance')->count());
        $this->http($this->direction, $this->a)->post('/operations/preventif/plans/'.$autre.'/suspendre')->assertRedirect();
        $this->http($this->direction, $this->a)->get('/operations/preventif')->assertOk()->assertSee('Reprendre');
        // Droits et isolation.
        $this->http($this->comptable, $this->a)->get('/operations/preventif')->assertOk()->assertDontSee('Générer toutes');
        $this->http($this->comptable, $this->a)->post('/operations/preventif/generer-tout')->assertForbidden();
        $this->http($this->comptable, $this->a)->post('/operations/preventif/plans/'.$plan.'/suspendre')->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/operations/preventif/plans/'.$plan.'/modifier')->assertNotFound();
        $this->http($this->directionB, $this->b)->post('/operations/preventif/plans/'.$plan.'/generer', ['date_prevue' => now()->addDay()->format('Y-m-d\T09:00')])->assertNotFound();
    }
}
