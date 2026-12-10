<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent030;
use App\Models\ExecutionRonde031;
use App\Models\PosteGarde030;
use App\Models\Ronde031;
use App\Models\Vacation030;
use App\Services\AgentsGarde030;
use App\Services\MandatsService024;
use App\Services\PostesGarde030;
use App\Services\RondesGarde031;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class RondesGarde031FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private RondesGarde031 $svc;
    private PosteGarde030 $poste;
    private PosteGarde030 $poste2;
    private Agent030 $a1;
    private Agent030 $a2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('031');
        foreach (['rondes_031', 'points_ronde_031', 'executions_ronde_031', 'controles_ronde_031', 'incidents_031'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        $this->svc = app(RondesGarde031::class);
        $this->connecter($this->direction, $this->a);
        $postes = app(PostesGarde030::class);
        $this->poste = $postes->creer($this->direction, ['client_id' => $this->client, 'site_client_id' => $this->site, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2]);
        $this->poste2 = $postes->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste B', 'type' => 'accueil', 'effectif_requis' => 1]);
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

    private function donnees(array $sur = []): array
    {
        return $sur + ['poste_id' => $this->poste->id, 'nom' => 'Ronde de nuit', 'frequence_min' => 120, 'consignes' => 'Rester vigilant.', 'points' => "Portail principal | PT-01\nParking visiteurs | PT-02\nLocal technique"];
    }

    private function ronde(array $sur = []): Ronde031
    {
        $this->connecter($this->direction, $this->a);
        return $this->svc->creer($this->direction, $this->donnees($sur));
    }

    /** Vacation terminée il y a $joursAvant jours : présence de 08:00 à 16:00 (ou durée donnée). */
    private function vacation(?Agent030 $agent = null, int $joursAvant = 1, string $statut = 'terminee', int $minutes = 480, ?PosteGarde030 $poste = null): Vacation030
    {
        $debut = now()->subDays($joursAvant)->setTime(8, 0);
        $fin = $debut->copy()->addMinutes($minutes);
        return Vacation030::query()->create(['poste_id' => ($poste ?? $this->poste)->id, 'agent_id' => ($agent ?? $this->a1)->id, 'debut' => $debut->format('Y-m-d H:i:s'),
            'fin' => $fin->format('Y-m-d H:i:s'), 'statut' => $statut, 'arrivee_le' => $statut === 'planifiee' ? null : $debut->format('Y-m-d H:i:s'),
            'depart_le' => $statut === 'terminee' ? $fin->format('Y-m-d H:i:s') : null]);
    }

    private function controles(Ronde031 $r, string $resultat = 'ok', array $sur = []): array
    {
        $c = [];
        foreach ($this->svc->points((int) $r->id) as $p) {
            $c[$p->id] = ['resultat' => $resultat];
        }
        return $sur + $c;
    }

    private function saisie(Ronde031 $r, ?Vacation030 $v, string $debut = '09:00', string $fin = '09:30', ?array $controles = null, array $sur = []): ExecutionRonde031
    {
        $jour = $v === null ? now()->subDay()->toDateString() : substr((string) $v->debut, 0, 10);
        $this->connecter($this->stock, $this->a);
        return $this->svc->saisir($this->stock, (int) $r->id, $sur + ['vacation_id' => $v?->id, 'debut' => $jour.' '.$debut.':00', 'fin' => $jour.' '.$fin.':00', 'controles' => $controles ?? $this->controles($r)]);
    }

    // ---------------------------------------------------------------- gestion des rondes et de leurs points

    public function test_creation_points_ordonnes_et_audit(): void
    {
        $r = $this->ronde();
        self::assertSame(['Ronde de nuit', 120, 1, $this->a], [$r->nom, (int) $r->frequence_min, (int) $r->actif, (int) $r->societe_id]);
        $pts = $this->svc->points((int) $r->id);
        self::assertSame([['Portail principal', 'PT-01', 1], ['Parking visiteurs', 'PT-02', 2], ['Local technique', null, 3]], array_map(static fn ($p) => [$p->libelle, $p->repere, (int) $p->ordre], $pts));
        self::assertSame("Portail principal | PT-01\nParking visiteurs | PT-02\nLocal technique", $this->svc->pointsTexte((int) $r->id));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'rondes_031')->where('row_id', $r->id)->where('action', 'create')->count());
        $ponctuelle = $this->ronde(['nom' => 'Ronde ponctuelle', 'frequence_min' => '', 'points' => 'Un seul point']);
        self::assertNull($ponctuelle->frequence_min);
    }

    public function test_validations_de_la_ronde_et_des_points(): void
    {
        $this->ronde();
        $posteB = null;
        $this->connecter($this->directionB, $this->b);
        $posteB = app(PostesGarde030::class)->creer($this->directionB, ['client_id' => $this->nouveauClient($this->b), 'nom' => 'Poste B2', 'type' => 'gardiennage', 'effectif_requis' => 1]);
        $this->connecter($this->direction, $this->a);
        $c = fn (array $sur) => fn () => $this->svc->creer($this->direction, $this->donnees($sur));
        $this->refus($c(['poste_id' => 999999999, 'nom' => 'X']), 'poste_id', 'poste inconnu');
        $this->refus($c(['poste_id' => $posteB->id, 'nom' => 'X']), 'poste_id', 'poste d’une autre société');
        $this->refus($c(['nom' => '']), 'nom', 'nom vide');
        $this->refus($c(['nom' => str_repeat('n', 151)]), 'nom', 'nom long');
        $this->refus($c([]), 'nom', 'doublon pour le poste');
        $this->refus($c(['nom' => 'Autre', 'frequence_min' => 14]), 'frequence_min', 'fréquence trop courte');
        $this->refus($c(['nom' => 'Autre', 'frequence_min' => 721]), 'frequence_min', 'fréquence trop longue');
        $this->refus($c(['nom' => 'Autre', 'consignes' => str_repeat('c', 5001)]), 'consignes', 'consignes longues');
        $this->refus($c(['nom' => 'Autre', 'points' => '']), 'points', 'aucun point');
        $this->refus($c(['nom' => 'Autre', 'points' => " \n  \n"]), 'points', 'lignes vides');
        $this->refus($c(['nom' => 'Autre', 'points' => ' | PT-01']), 'points', 'libellé vide');
        $this->refus($c(['nom' => 'Autre', 'points' => str_repeat('p', 151)]), 'points', 'libellé long');
        $this->refus($c(['nom' => 'Autre', 'points' => 'A | '.str_repeat('r', 81)]), 'points', 'repère long');
        $this->refus($c(['nom' => 'Autre', 'points' => "Portail\nPORTAIL"]), 'points', 'libellé en double (casse ignorée)');
        $this->refus($c(['nom' => 'Autre', 'points' => "A | R1\nB | r1"]), 'points', 'repère en double');
        $this->refus($c(['nom' => 'Autre', 'points' => implode("\n", array_map(static fn ($i) => 'Point '.$i, range(1, 51)))]), 'points', 'plus de 50 points');
        self::assertSame(1, Ronde031::query()->count(), 'aucune ronde créée après les refus');
        $ok = $this->svc->creer($this->direction, $this->donnees(['nom' => 'Cinquante', 'points' => implode("\n", array_map(static fn ($i) => 'Point '.$i, range(1, 50)))]));
        self::assertCount(50, $this->svc->points((int) $ok->id));
        $meme = $this->svc->creer($this->direction, $this->donnees(['poste_id' => $this->poste2->id]));
        self::assertSame((int) $this->poste2->id, (int) $meme->poste_id, 'le même nom est admis sur un autre poste');
    }

    public function test_modification_poste_immuable_et_synchronisation_des_points(): void
    {
        $r = $this->ronde();
        $ids = array_column(array_map(static fn ($p) => (array) $p, $this->svc->points((int) $r->id)), 'id', 'libelle');
        $this->refus(fn () => $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['poste_id' => $this->poste2->id])), 'poste_id', 'changement de poste');
        // Échange des repères, renommage par ajout/retrait, réordonnancement.
        $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['points' => "Local technique | PT-01\nPortail principal | PT-02\nToiture"]));
        $pts = array_column(array_map(static fn ($p) => (array) $p, $this->svc->points((int) $r->id)), null, 'libelle');
        self::assertSame(['PT-01', 'PT-02', null], [$pts['Local technique']['repere'], $pts['Portail principal']['repere'], $pts['Toiture']['repere']], 'échange de repères sans collision d’unicité');
        self::assertSame([(int) $ids['Portail principal'], (int) $ids['Local technique']], [(int) $pts['Portail principal']['id'], (int) $pts['Local technique']['id']], 'les points conservent leur identité');
        self::assertFalse(DB::table('points_ronde_031')->where('id', $ids['Parking visiteurs'])->exists(), 'point retiré sans contrôle : supprimé');
        self::assertSame(['Local technique', 'Portail principal', 'Toiture'], array_column($this->svc->points((int) $r->id), 'libelle'), 'ordre des lignes');
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'rondes_031')->where('row_id', $r->id)->count());
        $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['points' => "Local technique | PT-01\nPortail principal | PT-02\nToiture"]));
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'rondes_031')->where('row_id', $r->id)->count(), 'sans changement : pas d’audit');
        $m = $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['nom' => 'Ronde renommée', 'frequence_min' => 60, 'points' => "Local technique | PT-01\nPortail principal | PT-02\nToiture"]));
        self::assertSame(['Ronde renommée', 60], [$m->nom, (int) $m->frequence_min]);
    }

    public function test_un_point_deja_controle_est_desactive_puis_reactive(): void
    {
        $r = $this->ronde();
        $this->saisie($r, $this->vacation());
        $this->connecter($this->direction, $this->a);
        $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['points' => "Portail principal | PT-01\nLocal technique"]));
        $parking = DB::table('points_ronde_031')->where('ronde_id', $r->id)->where('libelle', 'Parking visiteurs')->first();
        self::assertSame(0, (int) $parking->actif, 'point contrôlé retiré : désactivé, pas supprimé');
        self::assertSame(['Portail principal', 'Local technique'], array_column($this->svc->points((int) $r->id), 'libelle'));
        self::assertCount(3, $this->svc->points((int) $r->id, false));
        $this->svc->modifier($this->direction, (int) $r->id, $this->donnees(['points' => "Portail principal | PT-01\nParking visiteurs | PT-02\nLocal technique"]));
        self::assertSame(1, (int) DB::table('points_ronde_031')->where('id', $parking->id)->value('actif'), 'rajouté : réactivé');
        self::assertSame(3, DB::table('points_ronde_031')->where('ronde_id', $r->id)->count());
    }

    public function test_bascule_et_droits_de_gestion(): void
    {
        $r = $this->ronde();
        $this->connecter($this->direction, $this->a);
        $this->svc->basculer($this->direction, (int) $r->id, false);
        self::assertSame(0, (int) $r->fresh()->actif);
        $this->svc->basculer($this->direction, (int) $r->id, false);
        $this->svc->basculer($this->direction, (int) $r->id, true);
        self::assertSame(1, (int) $r->fresh()->actif);
        self::assertSame(3, DB::table('audit_log')->where('table_name', 'rondes_031')->where('row_id', $r->id)->count(), 'création + désactivation + réactivation');
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        foreach ([$this->stock, $this->comptable, $this->lecteurGroupe, $intervenant] as $interdit) {
            $this->connecter($interdit, $this->a);
            foreach ([fn () => $this->svc->creer($interdit, $this->donnees(['nom' => 'X'])), fn () => $this->svc->basculer($interdit, (int) $r->id, false),
                fn () => $this->svc->modifier($interdit, (int) $r->id, $this->donnees())] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
    }

    // ---------------------------------------------------------------- saisie d'une ronde réalisée

    public function test_saisie_complete_avec_agent_deduit_de_la_vacation(): void
    {
        $r = $this->ronde();
        $v = $this->vacation($this->a2);
        $e = $this->saisie($r, $v, '09:00', '09:40', null, ['observations' => 'RAS', ]);
        self::assertSame(['complete', 3, 3, 0, 0, (int) $this->a2->id, (int) $v->id], [$e->statut, (int) $e->nb_points, (int) $e->nb_ok, (int) $e->nb_anomalies, (int) $e->nb_non_visites, (int) $e->agent_id, (int) $e->vacation_id]);
        self::assertSame(3, DB::table('controles_ronde_031')->where('execution_id', $e->id)->count());
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'executions_ronde_031')->where('row_id', $e->id)->where('action', 'create')->count());
        $detail = $this->svc->detail((int) $e->id);
        self::assertSame(['Portail principal', 'Parking visiteurs', 'Local technique'], array_column($detail['controles'], 'libelle'));
        self::assertSame('Marie', $detail['execution']->agent_prenom);
    }

    public function test_anomalie_non_visite_et_points_manquants(): void
    {
        $r = $this->ronde();
        $ids = array_map(static fn ($p) => (int) $p->id, $this->svc->points((int) $r->id));
        $e = $this->saisie($r, $this->vacation(), '09:00', '09:30', [$ids[0] => ['resultat' => 'anomalie', 'note' => 'Cadenas forcé'], $ids[1] => ['resultat' => 'ok']]);
        self::assertSame(['incomplete', 1, 1, 1], [$e->statut, (int) $e->nb_ok, (int) $e->nb_anomalies, (int) $e->nb_non_visites], 'le point non renseigné est « non visité »');
        self::assertSame('non_visite', DB::table('controles_ronde_031')->where('execution_id', $e->id)->where('point_id', $ids[2])->value('resultat'));
        $v = $this->vacation($this->a1, 2);
        $e2 = $this->saisie($r, $v, '09:00', '09:30', [$ids[0] => ['resultat' => 'ok'], $ids[1] => ['resultat' => 'anomalie', 'note' => 'Éclairage HS'], $ids[2] => ['resultat' => 'ok']]);
        self::assertSame(['complete', 1], [$e2->statut, (int) $e2->nb_anomalies], 'une anomalie constatée ne rend pas la ronde incomplète');
        $e3 = $this->saisie($r, $this->vacation($this->a1, 3), '09:00', '09:30', [$ids[0] => ['resultat' => 'non_visite'], $ids[1] => ['resultat' => 'non_visite'], $ids[2] => ['resultat' => 'non_visite']]);
        self::assertSame(['incomplete', 3], [$e3->statut, (int) $e3->nb_non_visites]);
    }

    public function test_validations_de_la_saisie_sans_effet_partiel(): void
    {
        $r = $this->ronde();
        $v = $this->vacation();
        $ids = array_map(static fn ($p) => (int) $p->id, $this->svc->points((int) $r->id));
        $jour = substr((string) $v->debut, 0, 10);
        $s = fn (array $sur) => fn () => $this->svc->saisir($this->stock, (int) $r->id, $sur + ['vacation_id' => $v->id, 'debut' => $jour.' 09:00:00', 'fin' => $jour.' 09:30:00', 'controles' => $this->controles($r)]);
        $this->connecter($this->stock, $this->a);
        $this->refus($s(['debut' => 'ce matin']), 'debut', 'date invalide');
        $this->refus($s(['fin' => $jour.' 08:30:00']), 'fin', 'fin avant le début');
        $this->refus($s(['fin' => now()->addHours(3)->format('Y-m-d H:i:s'), 'debut' => now()->addHour()->format('Y-m-d H:i:s'), 'vacation_id' => null]), 'fin', 'dans le futur');
        $this->refus($s(['debut' => now()->subDays(46)->format('Y-m-d H:i:s'), 'fin' => now()->subDays(46)->addMinutes(20)->format('Y-m-d H:i:s'), 'vacation_id' => null]), 'debut', 'plus de 45 jours');
        $this->refus($s(['debut' => $jour.' 08:00:00', 'fin' => $jour.' 16:01:00']), 'fin', 'plus de 8 heures');
        $this->refus($s(['observations' => str_repeat('o', 301)]), 'observations', 'observations longues');
        $this->refus($s(['controles' => $this->controles($r) + [999999999 => ['resultat' => 'ok']]]), 'controles.999999999', 'point étranger à la ronde');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'magie']] + $this->controles($r)]), 'controles.'.$ids[0].'.resultat', 'résultat inconnu');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'anomalie']] + $this->controles($r)]), 'controles.'.$ids[0].'.note', 'anomalie sans note');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'anomalie', 'note' => 'ok']] + $this->controles($r)]), 'controles.'.$ids[0].'.note', 'note trop courte');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'ok', 'note' => str_repeat('n', 301)]] + $this->controles($r)]), 'controles.'.$ids[0].'.note', 'note longue');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'ok', 'heure' => $jour.' 11:00:00']] + $this->controles($r)]), 'controles.'.$ids[0].'.heure', 'heure hors de la ronde');
        $this->refus($s(['controles' => [$ids[0] => ['resultat' => 'ok', 'heure' => 'midi']] + $this->controles($r)]), 'controles.'.$ids[0].'.heure', 'heure invalide');
        self::assertSame(0, ExecutionRonde031::query()->count());
        self::assertSame(0, DB::table('controles_ronde_031')->count());
        $this->saisie($r, $v, '09:00', '09:30', [$ids[0] => ['resultat' => 'ok', 'heure' => $jour.' 09:10:00']] + $this->controles($r));
        self::assertSame(1, ExecutionRonde031::query()->count());
    }

    public function test_la_ronde_doit_se_situer_pendant_la_presence_de_lagent(): void
    {
        $r = $this->ronde();
        $v = $this->vacation();       // présence 08:00 → 16:00
        $jour = substr((string) $v->debut, 0, 10);
        $this->connecter($this->stock, $this->a);
        $s = fn (string $debut, string $fin, ?Vacation030 $vac = null) => fn () => $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => ($vac ?? $v)->id, 'debut' => $jour.' '.$debut.':00', 'fin' => $jour.' '.$fin.':00', 'controles' => $this->controles($r)]);
        $this->refus($s('07:30', '08:30'), 'debut', 'avant l’arrivée');
        $this->refus($s('15:30', '16:30'), 'debut', 'après le départ');
        $this->refus($s('06:00', '07:00'), 'debut', 'avant la présence');
        $this->saisie($r, $v, '08:00', '08:30');   // pile à l'arrivée : admis
        $this->saisie($r, $v, '15:30', '16:00');   // pile au départ : admis
        $autrePoste = $this->vacation($this->a1, 2, 'terminee', 480, $this->poste2);
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => $autrePoste->id, 'debut' => substr((string) $autrePoste->debut, 0, 10).' 09:00:00', 'fin' => substr((string) $autrePoste->debut, 0, 10).' 09:30:00', 'controles' => []]), 'vacation_id', 'vacation d’un autre poste');
        $nonPointee = $this->vacation($this->a2, 3, 'planifiee');
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => $nonPointee->id, 'debut' => substr((string) $nonPointee->debut, 0, 10).' 09:00:00', 'fin' => substr((string) $nonPointee->debut, 0, 10).' 09:30:00', 'controles' => []]), 'vacation_id', 'vacation non pointée');
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => 999999999, 'debut' => $jour.' 09:00:00', 'fin' => $jour.' 09:30:00', 'controles' => []]), 'vacation_id', 'vacation inconnue');
        // Agent encore en poste : la ronde peut aller jusqu'à maintenant.
        $enCours = Vacation030::query()->create(['poste_id' => $this->poste->id, 'agent_id' => $this->a2->id, 'debut' => now()->subHours(3)->format('Y-m-d H:i:s'), 'fin' => now()->addHours(5)->format('Y-m-d H:i:s'),
            'statut' => 'en_cours', 'arrivee_le' => now()->subHours(3)->format('Y-m-d H:i:s')]);
        $e = $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => $enCours->id, 'debut' => now()->subHour()->format('Y-m-d H:i:s'), 'fin' => now()->subMinutes(30)->format('Y-m-d H:i:s'), 'controles' => $this->controles($r)]);
        self::assertSame((int) $this->a2->id, (int) $e->agent_id);
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['vacation_id' => $enCours->id, 'debut' => now()->subHours(4)->format('Y-m-d H:i:s'), 'fin' => now()->subHours(3)->subMinutes(30)->format('Y-m-d H:i:s'), 'controles' => []]), 'debut', 'avant l’arrivée de l’agent en cours');
    }

    public function test_agent_sans_vacation_doublons_et_ronde_inactive(): void
    {
        $r = $this->ronde();
        $this->connecter($this->stock, $this->a);
        $jour = now()->subDay()->toDateString();
        $base = ['debut' => $jour.' 09:00:00', 'fin' => $jour.' 09:30:00', 'controles' => $this->controles($r)];
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => 999999999] + $base), 'agent_id', 'agent inconnu');
        $this->connecter($this->direction, $this->a);
        app(AgentsGarde030::class)->changerStatut($this->direction, (int) $this->a2->id, 'suspendu');
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => $this->a2->id] + $base), 'agent_id', 'agent suspendu');
        $e = $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => $this->a1->id] + $base);
        self::assertSame([(int) $this->a1->id, null], [(int) $e->agent_id, $e->vacation_id]);
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => $this->a1->id, 'debut' => $jour.' 09:20:00', 'fin' => $jour.' 09:50:00', 'controles' => $this->controles($r)]), 'debut', 'plage déjà saisie');
        $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => $this->a1->id, 'debut' => $jour.' 09:30:00', 'fin' => $jour.' 10:00:00', 'controles' => $this->controles($r)]); // plages qui se touchent : admis
        $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => null, 'debut' => $jour.' 09:00:00', 'fin' => $jour.' 09:30:00', 'controles' => $this->controles($r)]); // sans agent : une autre « identité »
        $this->connecter($this->direction, $this->a);
        $this->svc->basculer($this->direction, (int) $r->id, false);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->svc->saisir($this->stock, (int) $r->id, ['agent_id' => $this->a1->id, 'debut' => $jour.' 12:00:00', 'fin' => $jour.' 12:30:00', 'controles' => []]), 'ronde', 'ronde désactivée');
    }

    public function test_droits_et_isolation_de_la_saisie(): void
    {
        $r = $this->ronde();
        $jour = now()->subDay()->toDateString();
        $donnees = ['agent_id' => $this->a1->id, 'debut' => $jour.' 09:00:00', 'fin' => $jour.' 09:30:00', 'controles' => $this->controles($r)];
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        foreach ([$this->comptable, $this->lecteurGroupe, $intervenant] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->svc->saisir($interdit, (int) $r->id, $donnees);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->directionB, $this->b);
        try {
            $this->svc->saisir($this->directionB, (int) $r->id, $donnees);
            self::fail('404 attendu');
        } catch (ModelNotFoundException) {
            self::addToAssertionCount(1);
        }
        self::assertSame([], $this->svc->liste([])->get()->all());
        self::assertSame(0, ExecutionRonde031::query()->count());
    }

    // ---------------------------------------------------------------- taux de réalisation

    public function test_taux_de_realisation_du_mois(): void
    {
        $r = $this->ronde();                                                          // toutes les 2 h
        $ponctuelle = $this->ronde(['nom' => 'Ronde ponctuelle', 'frequence_min' => '', 'points' => 'Point unique']);
        $inactive = $this->ronde(['nom' => 'Ronde ancienne', 'frequence_min' => 60, 'points' => 'Point ancien']);
        $v1 = $this->vacation($this->a1, 1, 'terminee', 480);                         // 4 rondes attendues
        $v2 = $this->vacation($this->a2, 1, 'terminee', 285);                         // 2 rondes attendues (285 min / 120)
        $debutV1 = substr((string) $v1->debut, 0, 7);
        $creneaux = [[ '08:30', '09:00'], ['10:30', '11:00'], ['12:30', '13:00'], ['14:30', '15:00']];
        foreach ([0, 1, 2] as $i) {
            $this->saisie($r, $v1, $creneaux[$i][0], $creneaux[$i][1]);
        }
        $ids = array_map(static fn ($p) => (int) $p->id, $this->svc->points((int) $r->id));
        $this->saisie($r, $v1, $creneaux[3][0], $creneaux[3][1], [$ids[0] => ['resultat' => 'anomalie', 'note' => 'Cadenas forcé'], $ids[1] => ['resultat' => 'ok']]);   // incomplète, 1 anomalie
        $this->saisie($r, $v2, '08:30', '09:00');
        $this->saisie($r, $v2, '10:30', '11:00');
        $this->saisie($ponctuelle, $v1, '09:30', '09:45');
        $this->connecter($this->direction, $this->a);
        $this->svc->basculer($this->direction, (int) $inactive->id, false);
        $this->saisie($r, null, '09:00', '09:30');                                    // sans vacation : exclue du taux
        $t = $this->svc->tauxRealisation($debutV1);
        $l = array_column($t['lignes'], null, 'ronde');
        self::assertSame([6, 5, 1, 1, 83.3], [$l['Ronde de nuit']['attendues'], $l['Ronde de nuit']['completes'], $l['Ronde de nuit']['incompletes'], $l['Ronde de nuit']['anomalies'], $l['Ronde de nuit']['taux']]);
        self::assertSame([0, 1, null], [$l['Ronde ponctuelle']['attendues'], $l['Ronde ponctuelle']['completes'], $l['Ronde ponctuelle']['taux']]);
        self::assertArrayNotHasKey('Ronde ancienne', $l, 'rien d’attendu ni de réalisé : ligne absente');
        self::assertSame([6, 6, 1, 1], [$t['total']['attendues'], $t['total']['completes'], $t['total']['incompletes'], $t['total']['anomalies']]);
        self::assertSame(100.0, $t['total']['taux'], 'complètes (5 + 1 ponctuelle) plafonnées à 100 %');
        $seul = $this->svc->tauxRealisation($debutV1, (int) $this->poste2->id);
        self::assertSame([], $seul['lignes']);
        self::assertNull($seul['total']['taux']);
        self::assertSame([], $this->svc->tauxRealisation(now()->subMonths(5)->format('Y-m'))['lignes']);
        foreach (['2026-13', 'mars', ''] as $mauvais) {
            try {
                $this->svc->tauxRealisation($mauvais);
                self::fail('Refus attendu : '.$mauvais);
            } catch (\Illuminate\Validation\ValidationException $e) {
                self::assertArrayHasKey('mois', $e->errors());
            }
        }
    }

    public function test_les_vacations_non_terminees_ne_generent_pas_dattente(): void
    {
        $r = $this->ronde();
        $this->vacation($this->a1, 1, 'en_cours');
        $this->vacation($this->a2, 2, 'planifiee');
        $this->vacation($this->a1, 3, 'absente');
        $this->connecter($this->direction, $this->a);
        self::assertSame([], $this->svc->tauxRealisation(now()->subDays(1)->format('Y-m'))['lignes']);
        self::assertNotNull($r);
    }

    // ---------------------------------------------------------------- historique, contraintes SQL, HTTP

    public function test_historique_filtre_et_contraintes_sql(): void
    {
        $r = $this->ronde();
        $r2 = $this->ronde(['nom' => 'Seconde', 'poste_id' => $this->poste2->id, 'points' => 'Hall']);
        $ids = array_map(static fn ($p) => (int) $p->id, $this->svc->points((int) $r->id));
        $v = $this->vacation();
        $this->saisie($r, $v, '09:00', '09:30');
        $this->saisie($r, $v, '11:00', '11:30', [$ids[0] => ['resultat' => 'anomalie', 'note' => 'Porte ouverte']]);
        $v2 = $this->vacation($this->a2, 2, 'terminee', 480, $this->poste2);
        $this->saisie($r2, $v2, '09:00', '09:30');
        $this->connecter($this->direction, $this->a);
        self::assertSame(3, $this->svc->executions([])->count());
        self::assertSame(2, $this->svc->executions(['poste_id' => $this->poste->id])->count());
        self::assertSame(1, $this->svc->executions(['ronde_id' => $r2->id])->count());
        self::assertSame(1, $this->svc->executions(['statut' => 'incomplete'])->count());
        self::assertSame(1, $this->svc->executions(['anomalies' => 1])->count());
        self::assertSame(2, $this->svc->executions(['du' => substr((string) $v->debut, 0, 10), 'au' => substr((string) $v->debut, 0, 10)])->count());
        self::assertSame('11:00', substr((string) $this->svc->executions([])->where('r.nom', 'Ronde de nuit')->first()->debut, 11, 5), 'plus récentes d’abord');
        $base = ['societe_id' => $this->a, 'ronde_id' => $r->id, 'debut' => '2026-05-01 09:00:00', 'fin' => '2026-05-01 09:30:00', 'statut' => 'complete', 'nb_points' => 3, 'nb_ok' => 3, 'nb_anomalies' => 0, 'nb_non_visites' => 0, 'created_at' => now(), 'updated_at' => now()];
        $cas = ['fin avant début' => ['fin' => '2026-05-01 08:00:00'] + $base, 'plus de 8 h' => ['fin' => '2026-05-01 17:01:00'] + $base, 'compteurs incohérents' => ['nb_ok' => 2] + $base,
            'fréquence trop courte' => null, 'doublon de point' => null];
        foreach (['fin avant début', 'plus de 8 h', 'compteurs incohérents'] as $nom) {
            try {
                DB::table('executions_ronde_031')->insert($cas[$nom]);
                self::fail('Contrainte attendue : '.$nom);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
        try {
            DB::table('rondes_031')->insert(['societe_id' => $this->a, 'poste_id' => $this->poste->id, 'nom' => 'Trop rapide', 'frequence_min' => 10, 'created_at' => now(), 'updated_at' => now()]);
            self::fail('Contrainte attendue : fréquence');
        } catch (QueryException) {
            self::addToAssertionCount(1);
        }
        try {
            DB::table('points_ronde_031')->insert(['societe_id' => $this->a, 'ronde_id' => $r->id, 'ordre' => 9, 'libelle' => 'Portail principal', 'created_at' => now(), 'updated_at' => now()]);
            self::fail('Contrainte attendue : libellé en double');
        } catch (QueryException) {
            self::addToAssertionCount(1);
        }
    }

    public function test_parcours_http_des_rondes(): void
    {
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes')->assertOk()->assertSee('Rondes')->assertSee('Nouvelle ronde');
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes/nouvelle')->assertOk();
        $corps = $this->donnees(['nom' => '<b>Ronde</b>']);
        $this->http($this->direction, $this->a)->post('/operations/garde/rondes', ['points' => ''] + $corps)->assertSessionHasErrors('points');
        $this->http($this->direction, $this->a)->post('/operations/garde/rondes', $corps)->assertRedirect('/operations/garde/rondes');
        $r = Ronde031::query()->firstOrFail();
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes')->assertOk()->assertSee('&lt;b&gt;Ronde&lt;/b&gt;', false)->assertDontSee('<b>Ronde</b>', false);
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes/'.$r->id.'/modifier')->assertOk()->assertSee('Portail principal');
        $this->http($this->direction, $this->a)->put('/operations/garde/rondes/'.$r->id, ['nom' => 'Renommée'] + $corps)->assertRedirect('/operations/garde/rondes');
        self::assertSame('Renommée', $r->fresh()->nom);
        $v = $this->vacation();
        $jour = substr((string) $v->debut, 0, 10);
        $this->http($this->stock, $this->a)->get('/operations/garde/rondes/'.$r->id.'/saisir')->assertOk()->assertSee('Portail principal')->assertSee('Parking visiteurs');
        $saisie = ['vacation_id' => $v->id, 'debut' => $jour.'T09:00', 'fin' => $jour.'T09:30', 'controles' => $this->controles($r)];
        $this->http($this->stock, $this->a)->post('/operations/garde/rondes/'.$r->id.'/executions', ['fin' => $jour.'T08:00'] + $saisie)->assertSessionHasErrors('fin');
        $ids = array_keys($this->controles($r));
        $this->http($this->stock, $this->a)->post('/operations/garde/rondes/'.$r->id.'/executions', ['controles' => [$ids[0] => ['resultat' => 'anomalie', 'note' => '']] + $this->controles($r)] + $saisie)->assertSessionHasErrors('controles.'.$ids[0].'.note');
        $this->http($this->stock, $this->a)->post('/operations/garde/rondes/'.$r->id.'/executions', ['controles' => [$ids[0] => ['resultat' => 'anomalie', 'note' => 'Cadenas forcé']] + $this->controles($r)] + $saisie)->assertRedirect()->assertSessionHas('succes');
        $e = ExecutionRonde031::query()->firstOrFail();
        $this->http($this->stock, $this->a)->get('/operations/garde/executions/'.$e->id)->assertOk()->assertSee('Cadenas forcé')->assertSee('Complète')->assertSee('Déclarer un incident');
        $this->http($this->stock, $this->a)->get('/operations/garde/executions?anomalies=1')->assertOk()->assertSee('Renommée');
        $this->http($this->stock, $this->a)->get('/operations/garde/executions?statut=inconnu')->assertSessionHasErrors('statut');
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes?mois='.substr((string) $v->debut, 0, 7))->assertOk()->assertSee('Taux de réalisation');
        $this->http($this->direction, $this->a)->get('/operations/garde/rondes?mois=mars')->assertSessionHasErrors('mois');
        $this->http($this->direction, $this->a)->post('/operations/garde/rondes/'.$r->id.'/bascule', ['actif' => 0])->assertRedirect('/operations/garde/rondes');
        self::assertSame(0, (int) $r->fresh()->actif);

        $this->http($this->stock, $this->a)->get('/operations/garde/rondes')->assertOk()->assertDontSee('Nouvelle ronde');
        $this->http($this->stock, $this->a)->post('/operations/garde/rondes', $this->donnees(['nom' => 'X']))->assertForbidden();
        $this->http($this->comptable, $this->a)->get('/operations/garde/rondes')->assertOk();
        $this->http($this->comptable, $this->a)->get('/operations/garde/rondes/'.$r->id.'/saisir')->assertForbidden();
        $this->http($this->comptable, $this->a)->post('/operations/garde/rondes/'.$r->id.'/executions', $saisie)->assertForbidden();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        foreach (['/operations/garde/rondes', '/operations/garde/executions', '/operations/garde/executions/'.$e->id] as $url) {
            $this->http($intervenant, $this->a)->get($url)->assertForbidden();
        }
        $this->http($this->directionB, $this->b)->get('/operations/garde/executions/'.$e->id)->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/operations/garde/rondes/'.$r->id.'/modifier')->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/operations/garde/rondes')->assertOk()->assertDontSee('Renommée');
    }
}
