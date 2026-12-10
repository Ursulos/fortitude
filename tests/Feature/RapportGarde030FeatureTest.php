<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Models\Vacation030;
use App\Services\AgentsGarde030;
use App\Services\MandatsService024;
use App\Services\PostesGarde030;
use App\Services\RapportGarde030;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class RapportGarde030FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private RapportGarde030 $rapport;
    private PosteGarde030 $p1;
    private PosteGarde030 $p2;
    private Agent030 $a1;
    private Agent030 $a2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('030');
        $this->rapport = app(RapportGarde030::class);
        $this->connecter($this->direction, $this->a);
        $postes = app(PostesGarde030::class);
        $this->p1 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2]);
        $this->p2 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste B', 'type' => 'accueil', 'effectif_requis' => 1]);
        $this->a1 = $this->agent('Rakoto', 'Jean');
        $this->a2 = $this->agent('Rabe', 'Marie');
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function agent(string $nom, string $prenom): Agent030
    {
        $this->connecter($this->direction, $this->a);
        return app(AgentsGarde030::class)->creer($this->direction, ['matricule' => 'AG-'.bin2hex(random_bytes(3)), 'nom' => $nom, 'prenom' => $prenom, 'date_entree' => '2025-01-01']);
    }

    private function vac(PosteGarde030 $p, ?Agent030 $a, string $debut, string $fin, string $statut = 'terminee', ?string $arrivee = null, ?string $depart = null): Vacation030
    {
        return Vacation030::query()->create(['poste_id' => $p->id, 'agent_id' => $a?->id, 'debut' => $debut, 'fin' => $fin, 'statut' => $statut, 'arrivee_le' => $arrivee, 'depart_le' => $depart]);
    }

    /** Mars 2026 : jeu de données dont tous les résultats sont calculés à la main (voir les assertions). */
    private function marsComplet(): void
    {
        $this->vac($this->p1, $this->a1, '2026-03-02 08:00:00', '2026-03-02 16:00:00', 'terminee', '2026-03-02 08:00:00', '2026-03-02 16:00:00');   // 8 h prestées
        $this->vac($this->p1, $this->a1, '2026-03-03 08:00:00', '2026-03-03 16:00:00', 'terminee', '2026-03-03 08:30:00', '2026-03-03 16:30:00');   // 8 h, retard 30 min
        $this->vac($this->p1, $this->a1, '2026-03-04 08:00:00', '2026-03-04 16:00:00', 'absente');
        $this->vac($this->p1, $this->a2, '2026-03-05 18:00:00', '2026-03-06 06:00:00', 'terminee', '2026-03-05 17:55:00', '2026-03-06 06:10:00');   // nuit : 12 h 15
        $this->vac($this->p1, null, '2026-03-07 08:00:00', '2026-03-07 16:00:00', 'planifiee');                                                      // à pourvoir
        $this->vac($this->p1, $this->a1, '2026-03-08 08:00:00', '2026-03-08 16:00:00', 'annulee');                                                   // exclue
        $this->vac($this->p1, $this->a2, '2026-03-09 08:00:00', '2026-03-09 16:00:00', 'planifiee');                                                 // ni pointée ni terminée
        $this->vac($this->p2, $this->a1, '2026-03-10 08:00:00', '2026-03-10 12:00:00', 'terminee', '2026-03-10 08:10:00', '2026-03-10 12:00:00');   // retard de 10 min : sous la tolérance
        $this->vac($this->p1, $this->a1, '2026-04-01 08:00:00', '2026-04-01 16:00:00', 'terminee', '2026-04-01 08:00:00', '2026-04-01 16:00:00');   // autre mois
    }

    private function ligne(array $r, string $poste, string $agent): array
    {
        foreach ($r['lignes'] as $l) {
            if ($l['poste'] === $poste && $l['agent'] === $agent) {
                return $l;
            }
        }
        self::fail('Ligne absente : '.$poste.' / '.$agent);
    }

    // ---------------------------------------------------------------- heures

    public function test_heures_prevues_et_prestees_par_poste_et_par_agent(): void
    {
        $this->marsComplet();
        $this->connecter($this->direction, $this->a);
        $r = $this->rapport->heures('2026-03');
        $l = $this->ligne($r, 'Poste principal', 'Jean Rakoto');
        self::assertSame([3, 24.0, 16.0, 1, 1, 30], [$l['vacations'], $l['prevues_h'], $l['prestees_h'], $l['absences'], $l['retards'], $l['retard_min']]);
        $l = $this->ligne($r, 'Poste principal', 'Marie Rabe');
        self::assertSame([2, 20.0, 12.25, 0, 0, 0], [$l['vacations'], $l['prevues_h'], $l['prestees_h'], $l['absences'], $l['retards'], $l['retard_min']], 'arrivée en avance : pas de retard ; vacation non pointée : 0 h prestée');
        $l = $this->ligne($r, 'Poste principal', 'À pourvoir');
        self::assertSame([1, 8.0, 0.0, 1], [$l['vacations'], $l['prevues_h'], $l['prestees_h'], $l['a_pourvoir']]);
        $l = $this->ligne($r, 'Poste B', 'Jean Rakoto');
        self::assertSame([1, 4.0, 3.83, 0], [$l['vacations'], $l['prevues_h'], $l['prestees_h'], $l['retards']], '10 minutes de retard : sous la tolérance de 15');
        self::assertCount(4, $r['lignes']);
        $t = $r['total'];
        self::assertSame([7, 56.0, 32.08, 1, 1, 30, 1], [$t['vacations'], $t['prevues_h'], $t['prestees_h'], $t['absences'], $t['retards'], $t['retard_min'], $t['a_pourvoir']]);
        $postes = array_column($r['postes'], null, 'poste');
        self::assertSame([6, 52.0, 28.25], [$postes['Poste principal']['vacations'], $postes['Poste principal']['prevues_h'], $postes['Poste principal']['prestees_h']]);
        self::assertSame([1, 4.0, 3.83], [$postes['Poste B']['vacations'], $postes['Poste B']['prevues_h'], $postes['Poste B']['prestees_h']]);
        $seul = $this->rapport->heures('2026-03', (int) $this->p2->id);
        self::assertSame([1, 4.0], [$seul['total']['vacations'], $seul['total']['prevues_h']]);
        self::assertSame([], $this->rapport->heures('2026-02')['lignes'], 'aucune vacation en février');
        self::assertSame(8.0, $this->rapport->heures('2026-04')['total']['prestees_h']);
        foreach (['2026-13', '2026-00', 'mars', '2026-3', ''] as $mauvais) {
            try {
                $this->rapport->heures($mauvais);
                self::fail('Refus attendu : '.$mauvais);
            } catch (ValidationException $e) {
                self::assertArrayHasKey('mois', $e->errors());
            }
        }
    }

    public function test_les_heures_ne_traversent_pas_les_societes(): void
    {
        $this->marsComplet();
        $this->connecter($this->directionB, $this->b);
        $r = $this->rapport->heures('2026-03');
        self::assertSame([[], 0], [$r['lignes'], $r['total']['vacations']]);
    }

    // ---------------------------------------------------------------- CSV

    public function test_export_csv_pour_tableur_francais(): void
    {
        $this->marsComplet();
        $this->connecter($this->direction, $this->a);
        $csv = $this->rapport->csv($this->rapport->heures('2026-03'));
        self::assertStringStartsWith("\xEF\xBB\xBFMois;Poste;Client;Agent;Matricule;Vacations;Heures prévues;Heures prestées;Absences;Retards;Minutes de retard\r\n", $csv);
        $lignes = explode("\r\n", rtrim($csv, "\r\n"));
        self::assertCount(1 + 4 + 1, $lignes, 'en-tête, quatre lignes, total');
        self::assertContains('2026-03;"Poste principal";"Hôtel Soleil";"Jean Rakoto";"'.$this->a1->matricule.'";3;24,00;16,00;1;1;30', $lignes);
        self::assertSame('2026-03;"TOTAL";"";"";"";7;56,00;32,08;1;1;30', end($lignes));
        self::assertStringContainsString(';3;24,00;16,00;1;1;30', $csv, 'décimales à la virgule');
    }

    public function test_les_formules_de_tableur_sont_neutralisees_dans_lexport(): void
    {
        $dangereux = $this->agent('Piege', '=HYPERLINK("http://exemple.invalide")');
        $this->vac($this->p1, $dangereux, '2026-03-02 08:00:00', '2026-03-02 09:00:00', 'terminee', '2026-03-02 08:00:00', '2026-03-02 09:00:00');
        $this->connecter($this->direction, $this->a);
        $csv = $this->rapport->csv($this->rapport->heures('2026-03'));
        self::assertStringNotContainsString(';"=HYPERLINK', $csv);
        self::assertStringContainsString('"HYPERLINK(""http://exemple.invalide"") Piege"', $csv, 'le « = » initial est retiré et les guillemets sont doublés');
    }

    // ---------------------------------------------------------------- indicateurs du moment

    public function test_indicateurs_du_moment(): void
    {
        $fmt = static fn (\DateTimeInterface $d): string => $d->format('Y-m-d H:i:s');
        $this->vac($this->p1, $this->a1, $fmt(now()->subHour()), $fmt(now()->addHours(7)), 'en_cours', $fmt(now()->subHour()));
        $this->vac($this->p1, $this->a2, $fmt(now()->subHour()), $fmt(now()->addHours(7)), 'en_cours', $fmt(now()->subHour()));
        $this->vac($this->p2, $this->a1, $fmt(now()->subHours(30)), $fmt(now()->subHours(22)), 'terminee', $fmt(now()->subHours(30)), $fmt(now()->subHours(22)));
        $this->vac($this->p1, null, $fmt(now()->addDay()), $fmt(now()->addDay()->addHours(8)), 'planifiee');                       // à pourvoir sous 7 jours
        $this->vac($this->p1, null, $fmt(now()->addDays(6)), $fmt(now()->addDays(6)->addHours(8)), 'planifiee');                   // à pourvoir sous 7 jours
        $this->vac($this->p1, null, $fmt(now()->addDays(8)), $fmt(now()->addDays(8)->addHours(8)), 'planifiee');                   // au-delà de 7 jours
        $this->vac($this->p1, null, $fmt(now()->subDays(2)), $fmt(now()->subDays(2)->addHours(8)), 'planifiee');                   // passée
        $this->vac($this->p2, $this->a2, $fmt(now()->subMinutes(30)), $fmt(now()->addHours(2)), 'planifiee');                       // non pointée (30 min)
        $this->vac($this->p2, $this->a1, $fmt(now()->subMinutes(5)), $fmt(now()->addHours(2)), 'planifiee');                        // dans la tolérance
        $this->vac($this->p2, $this->a1, $fmt(now()->subHours(6)), $fmt(now()->subHours(1)), 'planifiee');                          // finie : plus « non pointée »
        $this->vac($this->p1, $this->a2, $fmt(now()->startOfDay()->addMinute()), $fmt(now()->startOfDay()->addHour()), 'annulee');
        $habil = $this->agent('Habilitation', 'Proche');
        DB::table('agents_030')->where('id', $habil->id)->update(['habilitation_jusqu_au' => now()->addDays(10)->toDateString()]);
        $this->connecter($this->direction, $this->a);
        $i = $this->rapport->indicateurs();
        self::assertSame(2, $i['en_service']);
        self::assertSame(2, $i['a_pourvoir_7j']);
        self::assertSame(1, $i['non_pointees']);
        self::assertSame(1, $i['habilitations_proches']);
        self::assertGreaterThanOrEqual(2, $i['aujourdhui'], 'au moins les deux vacations en cours (ou davantage si elles débutent aujourd’hui)');
        self::assertIsFloat($i['heures_mois']);
    }

    public function test_heures_du_mois_en_cours(): void
    {
        $f = static fn (\DateTimeInterface $d): string => $d->format('Y-m-d H:i:s');
        $debut = \Carbon\CarbonImmutable::now()->startOfMonth()->addHours(8);
        $this->vac($this->p1, $this->a1, $f($debut), $f($debut->addHours(8)), 'terminee', $f($debut), $f($debut->addHours(8)));
        $avant = $debut->subMonth();
        $this->vac($this->p1, $this->a1, $f($avant), $f($avant->addHours(8)), 'terminee', $f($avant), $f($avant->addHours(8)));
        $this->connecter($this->direction, $this->a);
        self::assertSame(8.0, $this->rapport->indicateurs()['heures_mois'], 'seul le mois en cours est compté');
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0.0, $this->rapport->indicateurs()['heures_mois']);
    }

    // ---------------------------------------------------------------- HTTP

    public function test_pages_et_telechargement(): void
    {
        $this->marsComplet();
        $page = $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=2026-03')->assertOk();
        $page->assertSee('Heures prestées — 2026-03')->assertSee('32,08')->assertSee('Jean Rakoto')->assertSee('À pourvoir')->assertSee('Exporter en CSV');
        $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=2026-03&poste_id='.$this->p2->id)->assertOk()->assertDontSee('Marie Rabe');
        $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=2026-13')->assertSessionHasErrors('mois');
        $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=mars')->assertSessionHasErrors('mois');
        $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=2026-03&format=xml')->assertSessionHasErrors('format');
        $csv = $this->http($this->direction, $this->a)->get('/operations/garde/rapport?mois=2026-03&format=csv')->assertOk();
        $csv->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->assertHeader('Content-Disposition', 'attachment; filename="heures-gardiennage-2026-03.csv"');
        self::assertStringStartsWith("\xEF\xBB\xBFMois;Poste", $csv->getContent());
        $this->http($this->comptable, $this->a)->get('/operations/garde/rapport?mois=2026-03')->assertOk();
        $this->http($this->lecteurGroupe, $this->a)->get('/operations/garde/rapport?mois=2026-03&format=csv')->assertOk();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $this->http($intervenant, $this->a)->get('/operations/garde/rapport?mois=2026-03&format=csv')->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/operations/garde/rapport?mois=2026-03')->assertOk()->assertSee('Aucune vacation ce mois-ci.')->assertDontSee('Jean Rakoto');
        $tab = $this->http($this->direction, $this->a)->get('/operations/garde')->assertOk();
        $tab->assertSee('Agents en service')->assertSee('Heures prestées ce mois')->assertSee('Habilitations à renouveler');
    }
}
