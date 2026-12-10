<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\PerformanceCommerciale021K;
use App\Services\PilotageDirection021L;
use App\Support\PerformanceDevisNatifs026;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FixturesCommercial026;
use Tests\TestCase;

final class PerformanceDevisNatifs026FeatureTest extends TestCase
{
    use FixturesCommercial026;

    private int $c1;
    private int $c2;
    private int $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('026');
        $this->c1 = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->a, 'nom' => 'Commercial Un', 'user_id' => $this->commercial->id, 'actif' => 1]);
        $this->c2 = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->a, 'nom' => 'Commercial Deux', 'actif' => 1]);
        $this->client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function lire(?int $agence = null, ?int $societe = null): array
    {
        return app(PerformanceCommerciale021K::class)->lire($societe ?? $this->a, now()->format('Y-m'), now()->format('Y-m'), $agence);
    }

    private function ligneDe(array $bilan, int $commercial): object
    {
        foreach ($bilan['rows'] as $r) {
            if ($r->id === $commercial) {
                return $r;
            }
        }
        self::fail('Commercial absent du bilan : '.$commercial);
    }

    /** Jeu de données : 2 devis historiques + 1 proforma pour C1 ; 5 devis natifs de statuts et d'attributions variés. */
    private function jeuComplet(): array
    {
        DB::table('proformas')->insert(['societe_id' => $this->a, 'date_validation' => now()->toDateString(), 'client_id' => $this->client,
            'commercial_id' => $this->c1, 'vente_ht' => '100000.00']);
        foreach (['valide', 'en_cours'] as $etat) {
            DB::table('devis')->insert(['societe_id' => $this->a, 'date_devis' => now()->toDateString(), 'nom' => 'Devis V2 '.$etat, 'etat' => $etat, 'commercial_id' => $this->c1]);
        }
        app(PerformanceCommerciale021K::class)->objectif($this->a, ['commercial_id' => $this->c1, 'periode' => now()->format('Y-m'),
            'objectif_proformas_ht' => '700000.00', 'objectif_contrats' => 0, 'objectif_visites' => 0], $this->admin->id);

        $n1 = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $this->client]),
            [$this->ligne('Installation', 'ponctuel', '1', '100000.00', '0', '0'), $this->ligne('Télésurveillance', 'mensuel', '1', '30000.00'), $this->ligne('Maintenance', 'annuel', '1', '120000.00')]);
        $this->connecter($this->commercial, $this->a);
        $n2 = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client]), [$this->ligne('Matériel', 'ponctuel', '1', '50000.00')]);
        $this->svc->envoyer($this->commercial, (int) $n2->id);
        $n3 = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client, 'commercial_id' => $this->c2]), [$this->ligne('Extension', 'ponctuel', '1', '40000.00')]);
        $this->svc->envoyer($this->commercial, (int) $n3->id);
        $this->svc->refuser($this->commercial, (int) $n3->id, 'Budget insuffisant', false);
        $n4 = $this->devisAccepte($this->direction, $this->a, $this->donnees(['client_id' => $this->client]), [$this->ligne('Fourniture', 'ponctuel', '1', '20000.00', '0', '0')]);
        $this->connecter($this->commercial, $this->a);
        $n5 = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client]), [$this->ligne('Brouillon', 'ponctuel', '1', '99000.00')]);
        return compact('n1', 'n2', 'n3', 'n4', 'n5');
    }

    public function test_les_devis_natifs_sont_integres_au_calcul_par_commercial(): void
    {
        $this->jeuComplet();
        $bilan = $this->lire();
        $c1 = $this->ligneDe($bilan, $this->c1);
        self::assertSame([1, '100000.00'], [$c1->proformas, $c1->proformas_ht], 'données V2 inchangées');
        self::assertSame([4, 2], [$c1->devis, $c1->devis_valides], '2 devis V2 + 2 natifs émis ; 1 + 1 validés');
        self::assertEqualsWithDelta(50.0, $c1->taux_devis, 0.001);
        self::assertSame([1, '250000.00', '40000.00'], [$c1->natifs_acceptes, $c1->natifs_ht, $c1->natifs_recurrent], 'production signée et récurrent mensuel (30 000 + 120 000/12)');
        self::assertEqualsWithDelta(50.0, $c1->taux_objectif, 0.001, '(100 000 + 250 000) / 700 000');
        $c2 = $this->ligneDe($bilan, $this->c2);
        self::assertSame([1, 0, '0.00', 0], [$c2->devis, $c2->devis_valides, $c2->natifs_ht, $c2->natifs_acceptes], 'un devis refusé compte dans la cohorte, pas dans la production');
        self::assertSame([1, 1], [$bilan['non_attribues']['devis'], $bilan['non_attribues']['proformas']], 'devis sans commercial = non attribué, jamais imputé par défaut');
        self::assertSame('350000.00', $bilan['total_attribue']);
        self::assertCount(1, $bilan['months']);
        self::assertSame([now()->format('m/Y'), '370000.00'], [$bilan['months'][0]['label'], $bilan['months'][0]['montant']], 'proforma + tous les devis natifs acceptés du mois');
    }

    public function test_la_production_suit_la_date_dacceptation_et_la_cohorte_la_date_du_devis(): void
    {
        $n = $this->jeuComplet();
        DB::table('devis_commerciaux_025')->where('id', $n['n1']->id)->update(['date_decision' => now()->subYear()->toDateString()]);
        $c1 = $this->ligneDe($this->lire(), $this->c1);
        self::assertSame([0, '0.00', '0.00'], [$c1->natifs_acceptes, $c1->natifs_ht, $c1->natifs_recurrent], 'accepté hors période : pas de production');
        self::assertSame([4, 2], [$c1->devis, $c1->devis_valides], 'la cohorte reste datée du devis');
        $mois = $this->lire()['months'];
        self::assertSame('120000.00', $mois[0]['montant'], '100 000 (proforma V2) + 20 000 (devis sans commercial) seulement');
    }

    public function test_filtre_dagence_utilise_lagence_du_client(): void
    {
        $this->jeuComplet();
        $agence = (int) DB::table('agences')->insertGetId(['societe_id' => $this->a, 'code' => 'AGN', 'nom' => 'Agence Nord']);
        $clientNord = $this->client($this->a, 'CLN', 'Client Nord', $agence);
        $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $clientNord]), [$this->ligne('Pose', 'ponctuel', '1', '10000.00', '0', '0')]);
        $prospectSeul = $this->prospect($this->a);
        $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospectSeul]), [$this->ligne('Sans client', 'ponctuel', '1', '5000.00', '0', '0')]);

        $c1 = $this->ligneDe($this->lire($agence), $this->c1);
        self::assertSame([1, '10000.00', 1, 1], [$c1->natifs_acceptes, $c1->natifs_ht, $c1->devis, $c1->devis_valides],
            'seul le devis du client de l’agence ; les devis sans client ou d’une autre agence sont exclus');
        $tous = $this->ligneDe($this->lire(), $this->c1);
        self::assertSame(['265000.00', 3], [$tous->natifs_ht, $tous->natifs_acceptes], 'hors filtre, tout est compté (devis sans client inclus)');
    }

    public function test_isolation_entre_societes(): void
    {
        $this->jeuComplet();
        $cB = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->b, 'nom' => 'Commercial B', 'actif' => 1]);
        $commercialB = $this->membre('commercial', $this->b);
        DB::table('commerciaux')->where('id', $cB)->update(['user_id' => $commercialB->id]);
        $this->devisAccepte($commercialB, $this->b, $this->donnees(['client_id' => $this->client($this->b, 'CLB1')]), [$this->ligne('Pose B', 'ponctuel', '1', '77000.00', '0', '0')]);

        self::assertSame('350000.00', $this->lire()['total_attribue'], 'société A inchangée');
        $bilanB = $this->lire(null, $this->b);
        self::assertSame(['77000.00', '77000.00'], [$this->ligneDe($bilanB, $cB)->natifs_ht, $bilanB['total_attribue']]);
        self::assertSame([0, 0], [$bilanB['non_attribues']['devis'], $bilanB['non_attribues']['proformas']]);
    }

    public function test_fusion_mensuelle_conserve_la_serie_historique_et_reste_triee(): void
    {
        $this->jeuComplet();
        $debut = now()->startOfMonth()->subMonths(3)->toDateString();
        $fin = now()->endOfMonth()->toDateString();
        $historique = [(object) ['mois' => (int) now()->subMonths(2)->format('n'), 'annee' => (int) now()->subMonths(2)->format('Y'), 'montant' => '5.00'],
            (object) ['mois' => (int) now()->format('n'), 'annee' => (int) now()->format('Y'), 'montant' => '1000.00']];
        $fusion = PerformanceDevisNatifs026::fusionnerMensuels($historique, $this->a, $debut, $fin, null);
        self::assertSame(2, count($fusion));
        self::assertSame('5.00', $fusion[0]->montant, 'mois antérieur conservé');
        self::assertSame('271000.00', $fusion[1]->montant, '1 000 historiques + 270 000 natifs acceptés ce mois');
        self::assertSame([], PerformanceDevisNatifs026::fusionnerMensuels([], $this->b, $debut, $fin, null), 'aucune donnée pour une autre société');
    }

    public function test_pilotage_direction_et_pages_reprennent_les_devis_natifs(): void
    {
        $this->jeuComplet();
        $rapport = app(PilotageDirection021L::class)->lire($this->a, (int) now()->format('Y'));
        self::assertSame('370000.00', $rapport['production_validee_ht']);
        self::assertSame('350000.00', $rapport['production_attribuee_ht']);
        self::assertSame(1, $rapport['proformas_non_attribuees']);
        self::assertSame($this->c1, $rapport['commerciaux'][0]->id, 'classement : 350 000 pour le premier commercial');
        self::assertSame('Commercial Un', $rapport['commerciaux'][0]->nom);

        $page = $this->http($this->direction, $this->a)->get('/commercial/performance')->assertOk();
        $page->assertSee('dont devis natifs')->assertSee('Récurrent mensuel natif')->assertSee('250 000')->assertSee('350 000 Ar');
        $this->http($this->direction, $this->a)->get('/direction/pilotage')->assertOk()->assertSee('350 000 Ar');
    }
}
