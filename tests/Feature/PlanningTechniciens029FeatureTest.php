<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\SuiviOperations;
use App\Models\InterventionService;
use App\Services\MaintenancePreventive028;
use App\Services\PlanningTechniciens029;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class PlanningTechniciens029FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private PlanningTechniciens029 $planning;
    private int $t1;
    private int $t2;
    private string $jour;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('029');
        $this->planning = app(PlanningTechniciens029::class);
        $this->t1 = $this->membre('stock', $this->a)->id;
        $this->t2 = $this->membre('stock', $this->a)->id;
        $this->jour = now()->addDays(3)->toDateString();
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    /** Intervention planifiée pour un technicien à $heure ce jour-là (via l'action métier, donc avec les règles). */
    private function planifier(?int $technicien, string $heure, ?int $duree = null, ?int $societe = null, ?string $jour = null): InterventionService
    {
        $societe ??= $this->a;
        $acteur = $societe === $this->a ? $this->direction : $this->directionB;
        $client = $societe === $this->a ? $this->client : $this->nouveauClient($this->b);
        $site = $societe === $this->a ? $this->site : $this->nouveauSite($this->b, $client);
        $this->connecter($acteur, $societe);
        $ops = app(SuiviOperations::class);
        $ticket = $ops->creerTicket(['client_id' => $client, 'site_client_id' => $site, 'reference' => 'T'.bin2hex(random_bytes(5)), 'type' => 'panne', 'priorite' => 'normale',
            'objet' => 'Intervention de test', 'description' => 'Test', 'date_demande' => now()->toDateString()]);
        $i = $ops->planifierIntervention($ticket, ['technicien_id' => $technicien, 'date_prevue' => ($jour ?? $this->jour).' '.$heure.':00']);
        if ($duree !== null) {
            $i->forceFill(['duree_prevue_min' => $duree])->save();
        }
        return $i->fresh();
    }

    private function refusPlanning(callable $action, string $cible = 'date_prevue', string $contient = ''): ValidationException
    {
        try {
            $action();
        } catch (ValidationException $e) {
            self::assertArrayHasKey($cible, $e->errors(), json_encode(array_keys($e->errors())));
            if ($contient !== '') {
                self::assertStringContainsString($contient, $e->errors()[$cible][0]);
            }
            return $e;
        }
        self::fail('Refus attendu');
    }

    // ---------------------------------------------------------------- règle de chevauchement

    public function test_un_technicien_ne_peut_pas_etre_double_reserve(): void
    {
        $premiere = $this->planifier($this->t1, '10:00');
        $this->refusPlanning(fn () => $this->planifier($this->t1, '10:30'), 'date_prevue', substr((string) DB::table('tickets_services')->where('id', $premiere->ticket_id)->value('reference'), 0, 3));
        $this->refusPlanning(fn () => $this->planifier($this->t1, '09:30'), 'date_prevue', 'de 10:00 à 11:00');
        $this->refusPlanning(fn () => $this->planifier($this->t1, '10:00'));
        self::assertSame(1, InterventionService::query()->count());
        $this->planifier($this->t1, '11:00');   // plages qui se touchent : admis
        $this->planifier($this->t1, '09:00');   // 09:00–10:00 : admis
        $this->planifier($this->t2, '10:30');   // autre technicien
        $this->planifier(null, '10:30');        // non affecté : aucune contrainte
        $this->planifier($this->t1, '10:30', null, null, now()->addDays(4)->toDateString()); // autre jour
        self::assertSame(6, InterventionService::query()->count());
    }

    public function test_seules_les_interventions_planifiees_bloquent(): void
    {
        $i = $this->planifier($this->t1, '10:00');
        $i->forceFill(['statut' => 'annulee'])->save();
        $autre = $this->planifier($this->t1, '10:00');
        $autre->forceFill(['statut' => 'terminee', 'date_realisation' => now()->format('Y-m-d H:i:s'), 'resultat' => 'resolu', 'compte_rendu' => 'Fait'])->save();
        $this->planifier($this->t1, '10:15');
        // Réactiver l'annulée sur un créneau désormais occupé est refusé ; sur un créneau libre, accepté.
        $this->refusPlanning(fn () => $i->forceFill(['statut' => 'planifiee'])->save());
        self::assertSame('annulee', $this->intervention((int) $i->id)->statut);
        $i->forceFill(['date_prevue' => $this->jour.' 14:00:00'])->save();
        $i->forceFill(['statut' => 'planifiee'])->save();
        self::assertSame('planifiee', $this->intervention((int) $i->id)->statut);
    }

    public function test_changements_de_duree_ou_de_technicien_sont_controles(): void
    {
        $a = $this->planifier($this->t1, '10:00');
        $this->planifier($this->t1, '11:00');
        $c = $this->planifier($this->t2, '10:30');
        $this->refusPlanning(fn () => $a->forceFill(['duree_prevue_min' => 90])->save(), 'date_prevue', 'de 11:00 à 12:00');
        $this->refusPlanning(fn () => $c->forceFill(['technicien_id' => $this->t1])->save());
        $a->forceFill(['duree_prevue_min' => 30])->save();
        self::assertSame(30, (int) $this->intervention((int) $a->id)->duree_prevue_min);
        $a->forceFill(['duree_prevue_min' => 60])->save();
        self::assertSame(60, (int) $this->intervention((int) $a->id)->duree_prevue_min);
    }

    public function test_les_chevauchements_sont_detectes_entre_societes_sans_rien_reveler(): void
    {
        $prestataire = $this->utilisateur();
        DB::table('user_societes')->insert([['user_id' => $prestataire->id, 'societe_id' => $this->a, 'role' => 'stock'], ['user_id' => $prestataire->id, 'societe_id' => $this->b, 'role' => 'stock']]);
        $chezB = $this->planifier($prestataire->id, '10:00', null, $this->b);
        $refB = (string) DB::table('tickets_services')->where('id', $chezB->ticket_id)->value('reference');
        $e = $this->refusPlanning(fn () => $this->planifier($prestataire->id, '10:30', null, $this->a), 'date_prevue', 'une autre société');
        self::assertStringNotContainsString($refB, $e->errors()['date_prevue'][0], 'la référence du ticket de l’autre société n’est jamais révélée');
        $this->refusPlanning(fn () => $this->planifier($prestataire->id, '10:30', null, $this->b), 'date_prevue', $refB);
    }

    // ---------------------------------------------------------------- déplacements

    public function test_deplacement_valide_avec_audit_et_refus(): void
    {
        $i = $this->planifier($this->t1, '10:00');
        $this->planifier($this->t2, '15:00');
        $this->connecter($this->direction, $this->a);
        $d = fn (array $sur) => fn () => $this->planning->deplacer($this->direction, (int) $i->id, $sur + ['date_prevue' => $this->jour.' 11:30:00', 'technicien_id' => $this->t2, 'duree_prevue_min' => 60]);
        $this->refusPlanning($d(['date_prevue' => now()->subDay()->format('Y-m-d H:i:s')]), 'date_prevue', 'passé');
        $this->refusPlanning($d(['date_prevue' => 'bientôt']), 'date_prevue');
        $this->refusPlanning($d(['technicien_id' => $this->membre('stock', $this->b)->id]), 'technicien_id');
        $this->refusPlanning($d(['duree_prevue_min' => 10]), 'duree_prevue_min');
        $this->refusPlanning($d(['duree_prevue_min' => 721]), 'duree_prevue_min');
        $this->refusPlanning($d(['date_prevue' => $this->jour.' 14:30:00']), 'date_prevue', 'de 15:00 à 16:00');
        self::assertSame([$this->jour.' 10:00:00', $this->t1], [(string) $this->intervention((int) $i->id)->date_prevue, (int) $this->intervention((int) $i->id)->technicien_id], 'aucun effet après un refus');

        $deplacee = $this->planning->deplacer($this->direction, (int) $i->id, ['date_prevue' => $this->jour.' 11:30:00', 'technicien_id' => $this->t2, 'duree_prevue_min' => 90]);
        self::assertSame([$this->jour.' 11:30:00', $this->t2, 90], [(string) $deplacee->date_prevue, (int) $deplacee->technicien_id, (int) $deplacee->duree_prevue_min]);
        $audit = DB::table('audit_log')->where('table_name', 'interventions_services')->where('row_id', $i->id)->where('apres', 'like', '%replanifiee%')->get();
        self::assertCount(1, $audit);
        self::assertSame($this->t1, json_decode((string) $audit[0]->avant, true)['technicien_id']);
        $this->planning->deplacer($this->direction, (int) $i->id, ['date_prevue' => $this->jour.' 11:30:00', 'technicien_id' => $this->t2, 'duree_prevue_min' => 90]);
        self::assertSame(1, DB::table('audit_log')->where('row_id', $i->id)->where('apres', 'like', '%replanifiee%')->count(), 'sans changement : pas d’audit');
        $this->planning->deplacer($this->direction, (int) $i->id, ['date_prevue' => $this->jour.' 11:30:00', 'technicien_id' => '', 'duree_prevue_min' => 90]);
        self::assertNull($this->intervention((int) $i->id)->technicien_id, 'retour à « non affecté »');
    }

    public function test_deplacement_reserve_aux_interventions_planifiees_et_aux_roles_autorises(): void
    {
        $i = $this->planifier($this->t1, '10:00');
        $fin = $this->planifier($this->t1, '12:00');
        $fin->forceFill(['statut' => 'terminee', 'date_realisation' => now()->format('Y-m-d H:i:s'), 'resultat' => 'resolu', 'compte_rendu' => 'Fait'])->save();
        $donnees = ['date_prevue' => $this->jour.' 16:00:00', 'technicien_id' => $this->t1, 'duree_prevue_min' => 60];
        $this->connecter($this->direction, $this->a);
        $this->refusPlanning(fn () => $this->planning->deplacer($this->direction, (int) $fin->id, $donnees), 'intervention');
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->planning->deplacer($interdit, (int) $i->id, $donnees);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->directionB, $this->b);
        try {
            $this->planning->deplacer($this->directionB, (int) $i->id, $donnees);
            self::fail('404 attendu');
        } catch (ModelNotFoundException) {
            self::addToAssertionCount(1);
        }
    }

    // ---------------------------------------------------------------- créneaux libres et génération groupée

    public function test_prochain_creneau_libre(): void
    {
        $this->planifier($this->t1, '09:00', 60);
        $this->planifier($this->t1, '10:00', 67);
        $slot = fn (int $duree, ?int $t = null) => $this->planning->prochainCreneauLibre($t ?? $this->t1, $this->jour, $duree);
        self::assertSame($this->jour.' 11:15:00', $slot(60), 'après 10:00 + 67 min = 11:07, arrondi au quart d’heure');
        self::assertSame($this->jour.' 09:00:00', $slot(60, $this->t2));
        self::assertSame($this->jour.' 09:00:00', $this->planning->prochainCreneauLibre(null, $this->jour, 60));
        $this->planifier($this->t2, '09:00', 480); // 09:00–17:00
        self::assertSame(now()->addDays(4)->toDateString().' 09:00:00', $slot(120, $this->t2), 'la journée de 9 h à 18 h est pleine : jour suivant');
        self::assertSame($this->jour.' 17:00:00', $slot(60, $this->t2), 'une heure tient encore avant 18 h');
    }

    public function test_generation_groupee_enchaine_les_visites_du_meme_technicien(): void
    {
        for ($k = 0; $k < 7; $k++) {
            $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(2)->toDateString(), 'technicien_defaut_id' => $this->t1, 'duree_visite_min' => 90, 'objet' => 'Plan '.$k]);
        }
        $this->connecter($this->direction, $this->a);
        $r = app(MaintenancePreventive028::class)->genererToutes($this->direction);
        self::assertSame([7, []], [$r['generees'], $r['echecs']]);
        $jour = now()->addDays(2)->toDateString();
        $suivant = now()->addDays(3)->toDateString();
        $creneaux = DB::table('interventions_services as i')->join('visites_maintenance_028 as v', 'v.ticket_id', '=', 'i.ticket_id')->orderBy('i.date_prevue')->pluck('i.date_prevue')->all();
        self::assertSame([$jour.' 09:00:00', $jour.' 10:30:00', $jour.' 12:00:00', $jour.' 13:30:00', $jour.' 15:00:00', $jour.' 16:30:00', $suivant.' 09:00:00'], $creneaux,
            'créneaux successifs de 90 minutes ; la septième visite passe au jour suivant');
    }

    public function test_generation_manuelle_sur_un_creneau_occupe_est_refusee_et_la_groupee_evite_lexistant(): void
    {
        $this->planifier($this->t1, '09:00', 180, null, now()->addDay()->toDateString()); // 09:00–12:00 demain
        $plan = $this->nouveauPlan($this->a, ['prochaine_visite' => now()->addDays(2)->toDateString(), 'technicien_defaut_id' => $this->t1, 'duree_visite_min' => 60]);
        $prev = app(MaintenancePreventive028::class);
        $this->connecter($this->direction, $this->a);
        $this->refusPlanning(fn () => $prev->generer($this->direction, $plan, ['date_prevue' => now()->addDay()->format('Y-m-d').' 10:00:00', 'technicien_id' => $this->t1]));
        self::assertSame(0, DB::table('visites_maintenance_028')->count(), 'aucun ticket ni visite créés');
        $r = $prev->genererToutes($this->direction);
        self::assertSame(1, $r['generees']);
        self::assertSame(now()->addDays(2)->toDateString().' 09:00:00', (string) DB::table('interventions_services as i')->join('visites_maintenance_028 as v', 'v.ticket_id', '=', 'i.ticket_id')->value('i.date_prevue'));
    }

    // ---------------------------------------------------------------- vue hebdomadaire

    public function test_semaine_regroupe_par_technicien_et_par_jour(): void
    {
        $lundi = \Carbon\CarbonImmutable::parse($this->jour)->startOfWeek()->toDateString();
        $dimanche = \Carbon\CarbonImmutable::parse($lundi)->addDays(6)->toDateString();
        $this->planifier($this->t1, '10:00', null, null, $lundi);
        $this->planifier($this->t1, '14:00', 90, null, $lundi);
        $this->planifier($this->t2, '23:30', 30, null, $dimanche);
        $this->planifier($this->t2, '00:00', null, null, \Carbon\CarbonImmutable::parse($lundi)->addWeek()->toDateString()); // semaine suivante
        $this->planifier(null, '08:00', null, null, $lundi);
        $annulee = $this->planifier($this->t2, '08:00', null, null, $lundi);
        $annulee->forceFill(['statut' => 'annulee'])->save();
        $this->planifier($this->membre('stock', $this->b)->id, '10:00', null, $this->b, $lundi);
        $this->connecter($this->direction, $this->a);
        $s = $this->planning->semaine($this->jour);
        self::assertSame([$lundi, $dimanche, 4], [$s['semaine']['debut'], $s['semaine']['fin'], $s['total']]);
        $parId = array_column($s['lignes'], 'nombre', 'technicien_id');
        self::assertSame([2, 1], [$parId[$this->t1], $parId[$this->t2]]);
        $derniere = $s['lignes'][array_key_last($s['lignes'])];
        self::assertSame(['Non affectées', 1], [$derniere['nom'], $derniere['nombre']]);
        $ligne1 = array_values(array_filter($s['lignes'], fn ($l) => $l['technicien_id'] === $this->t1))[0];
        self::assertSame(['10:00', '14:00'], array_column($ligne1['jours'][$lundi], 'heure_debut'));
        self::assertSame(['11:00', '15:30'], array_column($ligne1['jours'][$lundi], 'heure_fin'));
        $ligne2 = array_values(array_filter($s['lignes'], fn ($l) => $l['technicien_id'] === $this->t2))[0];
        self::assertSame('23:30', $ligne2['jours'][$dimanche][0]['heure_debut'], 'dimanche 23 h 30 appartient à la semaine');
        self::assertSame(0, $s['conflits']);
        $seul = $this->planning->semaine($this->jour, $this->t1);
        self::assertSame([2, 1], [$seul['total'], count($seul['lignes'])]);
    }

    public function test_les_chevauchements_historiques_sont_signales_sans_bloquer(): void
    {
        $a = $this->planifier($this->t1, '10:00');
        $b = $this->planifier($this->t1, '12:00');
        DB::table('interventions_services')->where('id', $b->id)->update(['date_prevue' => $this->jour.' 10:30:00']); // héritage : contourne la règle
        $c = $this->planifier($this->t1, '15:00');
        $c->forceFill(['statut' => 'terminee', 'date_realisation' => now()->format('Y-m-d H:i:s'), 'resultat' => 'resolu', 'compte_rendu' => 'Fait'])->save();
        DB::table('interventions_services')->where('id', $c->id)->update(['date_prevue' => $this->jour.' 10:15:00']);
        $this->connecter($this->direction, $this->a);
        $s = $this->planning->semaine($this->jour);
        $cellules = [];
        foreach ($s['lignes'] as $l) {
            foreach ($l['jours'] as $jours) {
                array_push($cellules, ...$jours);
            }
        }
        $flags = array_column($cellules, 'conflit', 'id');
        self::assertSame([true, true, false], [$flags[(int) $a->id], $flags[(int) $b->id], $flags[(int) $c->id]], 'une terminée ne compte pas dans les chevauchements');
        self::assertSame(2, $s['conflits']);
        // Un chevauchement hérité n'empêche pas de terminer une autre intervention.
        $a->forceFill(['statut' => 'terminee', 'date_realisation' => now()->format('Y-m-d H:i:s'), 'resultat' => 'resolu', 'compte_rendu' => 'Fait'])->save();
        self::assertSame('terminee', $this->intervention((int) $a->id)->statut);
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_du_planning(): void
    {
        $i = $this->planifier($this->t1, '10:00');
        $this->planifier($this->t1, '11:00');
        DB::table('clients')->where('id', $this->client)->update(['nom' => '<script>alert(1)</script>']);
        $page = $this->http($this->direction, $this->a)->get('/operations/planning?date='.$this->jour)->assertOk();
        $page->assertSee('Planning des techniciens')->assertSee('10:00–11:00')->assertSee('Compte de test 028')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->http($this->direction, $this->a)->get('/operations/planning?date=hier')->assertSessionHasErrors('date');
        $this->http($this->direction, $this->a)->get('/operations/planning?technicien_id='.$this->t2.'&date='.$this->jour)->assertOk()->assertDontSee('10:00–11:00');
        $url = '/operations/planning/interventions/'.$i->id.'/deplacer';
        $corps = ['date_prevue' => $this->jour.'T11:30', 'technicien_id' => $this->t1, 'duree_prevue_min' => 60, 'date' => $this->jour];
        $this->http($this->direction, $this->a)->post($url, $corps)->assertRedirect()->assertSessionHasErrors('date_prevue'); // chevauche 11:00–12:00
        self::assertSame($this->jour.' 10:00:00', (string) $this->intervention((int) $i->id)->date_prevue);
        $this->http($this->direction, $this->a)->post($url, ['duree_prevue_min' => 5] + $corps)->assertSessionHasErrors('duree_prevue_min');
        $ok = $this->http($this->direction, $this->a)->post($url, ['date_prevue' => $this->jour.'T16:00'] + $corps);
        $ok->assertRedirect(route('operations.planning.index', ['date' => $this->jour]))->assertSessionHas('succes');
        self::assertSame($this->jour.' 16:00:00', (string) $this->intervention((int) $i->id)->date_prevue);
        $this->http($this->comptable, $this->a)->get('/operations/planning?date='.$this->jour)->assertOk()->assertDontSee('Replanifier');
        $this->http($this->comptable, $this->a)->post($url, $corps)->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post($url, $corps)->assertForbidden();
        $this->http($this->directionB, $this->b)->post($url, $corps)->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/operations/planning?date='.$this->jour)->assertOk()->assertDontSee((string) DB::table('tickets_services')->where('id', $i->ticket_id)->value('reference'));
    }
}
