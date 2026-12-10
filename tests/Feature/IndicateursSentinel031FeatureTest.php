<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ExecutionRonde031;
use App\Models\Incident031;
use App\Models\PosteGarde030;
use App\Models\Vacation030;
use App\Services\AgentsGarde030;
use App\Services\IndicateursSentinel031;
use App\Services\MandatsService024;
use App\Services\PostesGarde030;
use App\Services\RondesGarde031;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class IndicateursSentinel031FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private IndicateursSentinel031 $ind;
    private PosteGarde030 $p1;
    private PosteGarde030 $p2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('031');
        $this->ind = app(IndicateursSentinel031::class);
        $this->connecter($this->direction, $this->a);
        $postes = app(PostesGarde030::class);
        $this->p1 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2]);
        $this->p2 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste B', 'type' => 'accueil', 'effectif_requis' => 1]);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function incident(PosteGarde030 $p, string $gravite, string $statut, string $survenu, ?string $clos = null, string $type = 'intrusion'): Incident031
    {
        return Incident031::query()->create(['poste_id' => $p->id, 'survenu_le' => $survenu, 'type' => $type, 'gravite' => $gravite, 'description' => 'Incident de test',
            'statut' => $statut, 'clos_le' => $clos]);
    }

    private function jeuIncidents(): void
    {
        $f = static fn (CarbonImmutable $d): string => $d->format('Y-m-d H:i:s');
        $n = CarbonImmutable::now();
        $this->incident($this->p1, 'critique', 'ouvert', $f($n->subDays(2)));
        $this->incident($this->p1, 'majeure', 'suivi', $f($n->subDays(3)));
        $this->incident($this->p2, 'mineure', 'ouvert', $f($n->subHour()));
        $dix = $n->subDays(10)->setTime(8, 0);
        $this->incident($this->p1, 'mineure', 'clos', $f($dix), $f($dix->addHours(5)));                       // clôturé en 5 h
        $vingt = $n->subDays(20)->setTime(8, 0);
        $this->incident($this->p2, 'majeure', 'clos', $f($vingt), $f($vingt->addHours(10)));                  // clôturé en 10 h
        $ancien = $n->subDays(200)->setTime(8, 0);
        $this->incident($this->p1, 'critique', 'clos', $f($ancien), $f($ancien->addHours(100)));              // hors période de 90 jours
    }

    public function test_indicateurs_des_incidents(): void
    {
        $this->jeuIncidents();
        $this->connecter($this->direction, $this->a);
        $i = $this->ind->lire()['incidents'];
        self::assertSame([3, 1, 1, 1], [$i['ouverts'], $i['critiques'], $i['majeurs'], $i['mineurs']]);
        self::assertSame(7.5, $i['delai_cloture_h'], '(5 h + 10 h) / 2 ; l’incident de 200 jours est hors période');
        $debutMois = CarbonImmutable::now()->startOfMonth();
        $attendu = Incident031::query()->where('survenu_le', '>=', $debutMois->format('Y-m-d H:i:s'))->count();
        self::assertSame($attendu, $i['du_mois']);
        self::assertSame([['poste' => 'Poste principal', 'incidents' => 3], ['poste' => 'Poste B', 'incidents' => 2]], $i['par_poste'], 'sur 90 jours, le plus concerné d’abord');
        self::assertCount(1, $i['critiques_ouverts']);
        self::assertSame(['Poste principal', 'ouvert'], [$i['critiques_ouverts'][0]->poste_nom, $i['critiques_ouverts'][0]->statut]);
    }

    public function test_aucun_incident_aucune_division_par_zero(): void
    {
        $this->connecter($this->direction, $this->a);
        $t = $this->ind->lire();
        self::assertSame([0, 0, 0, 0, null, 0, [], []], [$t['incidents']['ouverts'], $t['incidents']['critiques'], $t['incidents']['majeurs'], $t['incidents']['mineurs'],
            $t['incidents']['delai_cloture_h'], $t['incidents']['du_mois'], $t['incidents']['critiques_ouverts'], $t['incidents']['par_poste']]);
        self::assertSame([null, 0, 0, 0], [$t['rondes']['taux'], $t['rondes']['attendues'], $t['rondes']['completes'], $t['rondes']['anomalies']]);
        self::assertArrayHasKey('en_service', $t['presence']);
    }

    public function test_taux_de_realisation_des_rondes_du_mois(): void
    {
        $this->connecter($this->direction, $this->a);
        $agent = app(AgentsGarde030::class)->creer($this->direction, ['matricule' => 'AG-1', 'nom' => 'Rakoto', 'prenom' => 'Jean', 'date_entree' => '2025-01-01']);
        $ronde = app(RondesGarde031::class)->creer($this->direction, ['poste_id' => $this->p1->id, 'nom' => 'Ronde de nuit', 'frequence_min' => 120, 'points' => "Portail\nParking"]);
        $debut = CarbonImmutable::now()->startOfMonth()->addHours(8);
        $f = static fn (CarbonImmutable $d): string => $d->format('Y-m-d H:i:s');
        $v = Vacation030::query()->create(['poste_id' => $this->p1->id, 'agent_id' => $agent->id, 'debut' => $f($debut), 'fin' => $f($debut->addHours(8)), 'statut' => 'terminee',
            'arrivee_le' => $f($debut), 'depart_le' => $f($debut->addHours(8))]);                                    // 4 rondes attendues
        foreach ([[0, 'complete', 0, 0], [2, 'complete', 1, 0], [4, 'complete', 0, 0], [6, 'incomplete', 2, 1]] as [$h, $statut, $anomalies, $nonVisites]) {
            ExecutionRonde031::query()->create(['ronde_id' => $ronde->id, 'vacation_id' => $v->id, 'agent_id' => $agent->id, 'debut' => $f($debut->addHours($h)), 'fin' => $f($debut->addHours($h)->addMinutes(30)),
                'statut' => $statut, 'nb_points' => 3, 'nb_ok' => 3 - $anomalies - $nonVisites, 'nb_anomalies' => $anomalies, 'nb_non_visites' => $nonVisites]);
        }
        $r = $this->ind->lire()['rondes'];
        self::assertSame([CarbonImmutable::now()->format('Y-m'), 75.0, 4, 3, 1, 3], [$r['mois'], $r['taux'], $r['attendues'], $r['completes'], $r['incompletes'], $r['anomalies']]);
        $this->connecter($this->directionB, $this->b);
        self::assertSame([null, 0], [$this->ind->lire()['rondes']['taux'], $this->ind->lire()['incidents']['ouverts']], 'isolation entre sociétés');
    }

    public function test_page_du_tableau_de_bord_et_droits(): void
    {
        $this->jeuIncidents();
        $page = $this->http($this->direction, $this->a)->get('/operations/garde')->assertOk();
        $page->assertSee('Gardiennage (Sentinel)')->assertSee('Taux de réalisation')->assertSee('Critiques ouverts')->assertSee('Délai moyen de clôture')->assertSee('7,5 h')
            ->assertSee('Postes les plus concernés')->assertSee('Poste principal')->assertSee('Rondes incomplètes')->assertSee('Agents en service');
        $this->http($this->comptable, $this->a)->get('/operations/garde')->assertOk()->assertSee('Incidents');
        $this->http($this->lecteurGroupe, $this->a)->get('/operations/garde')->assertOk();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $this->http($intervenant, $this->a)->get('/operations/garde')->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/operations/garde')->assertOk()->assertDontSee('Poste principal')->assertSee('Gardiennage (Sentinel)');
        self::assertSame(2, DB::table('postes_garde_030')->where('societe_id', $this->a)->count());
    }
}
