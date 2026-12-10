<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Models\Vacation030;
use App\Services\AgentsGarde030;
use App\Services\MandatsService024;
use App\Services\PostesGarde030;
use App\Services\VacationsGarde030;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class VacationsGarde030FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private VacationsGarde030 $vac;
    private PosteGarde030 $poste;
    private Agent030 $a1;
    private Agent030 $a2;
    private string $jour;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('030');
        $this->vac = app(VacationsGarde030::class);
        $this->jour = now()->addDays(3)->toDateString();
        $this->connecter($this->direction, $this->a);
        $this->poste = app(PostesGarde030::class)->creer($this->direction, ['client_id' => $this->client, 'site_client_id' => $this->site, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2]);
        $this->a1 = $this->agent('Rakoto', 'Jean');
        $this->a2 = $this->agent('Rabe', 'Marie');
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function agent(string $nom, string $prenom, array $sur = []): Agent030
    {
        $this->connecter($this->direction, $this->a);
        return app(AgentsGarde030::class)->creer($this->direction, $sur + ['matricule' => 'AG-'.bin2hex(random_bytes(3)), 'nom' => $nom, 'prenom' => $prenom,
            'habilitation_jusqu_au' => now()->addYear()->toDateString(), 'date_entree' => now()->subYear()->toDateString()]);
    }

    private function creer(?int $agent, string $debut = '08:00', string $fin = '16:00', ?string $jour = null, array $sur = []): Vacation030
    {
        $this->connecter($this->stock, $this->a);
        return $this->vac->creer($this->stock, $sur + ['poste_id' => $this->poste->id, 'agent_id' => $agent, 'jour' => $jour ?? $this->jour, 'heure_debut' => $debut, 'heure_fin' => $fin]);
    }

    /** Vacation insérée directement (dates libres, y compris le passé proche) sans passer par les règles de planification. */
    private function brute(?int $agent, string $debut, string $fin, string $statut = 'planifiee', array $sur = []): Vacation030
    {
        return Vacation030::query()->create($sur + ['poste_id' => $this->poste->id, 'agent_id' => $agent, 'debut' => $debut, 'fin' => $fin, 'statut' => $statut]);
    }

    private function jours(int $n): string
    {
        return now()->addDays($n)->toDateString();
    }

    // ---------------------------------------------------------------- création

    public function test_creation_de_jour_de_nuit_et_a_pourvoir_avec_audit(): void
    {
        $jour = $this->creer((int) $this->a1->id);
        self::assertSame([$this->jour.' 08:00:00', $this->jour.' 16:00:00', 'planifiee'], [(string) $jour->debut, (string) $jour->fin, $jour->statut]);
        $nuit = $this->creer((int) $this->a2->id, '18:00', '06:00');
        self::assertSame([$this->jour.' 18:00:00', now()->addDays(4)->toDateString().' 06:00:00'], [(string) $nuit->debut, (string) $nuit->fin], 'la vacation de nuit finit le lendemain');
        $ouverte = $this->creer(null, '08:00', '16:00');
        self::assertNull($ouverte->agent_id);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'vacations_030')->where('row_id', $jour->id)->where('action', 'create')->count());
    }

    public function test_validations_de_creation(): void
    {
        $inactif = app(PostesGarde030::class)->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste fermé', 'type' => 'accueil', 'effectif_requis' => 1]);
        app(PostesGarde030::class)->basculer($this->direction, (int) $inactif->id, false);
        $posteB = null;
        $this->connecter($this->directionB, $this->b);
        $clientB = $this->nouveauClient($this->b);
        $posteB = app(PostesGarde030::class)->creer($this->directionB, ['client_id' => $clientB, 'nom' => 'Poste B', 'type' => 'gardiennage', 'effectif_requis' => 1]);
        $agentB = app(AgentsGarde030::class)->creer($this->directionB, ['matricule' => 'B1', 'nom' => 'Autre', 'prenom' => 'Société', 'date_entree' => '2025-01-01']);
        $this->connecter($this->stock, $this->a);
        $c = fn (array $sur) => fn () => $this->vac->creer($this->stock, $sur + ['poste_id' => $this->poste->id, 'agent_id' => null, 'jour' => $this->jour, 'heure_debut' => '08:00', 'heure_fin' => '16:00']);
        $this->refus($c(['poste_id' => 999999999]), 'poste_id', 'poste inconnu');
        $this->refus($c(['poste_id' => $posteB->id]), 'poste_id', 'poste d’une autre société');
        $this->refus($c(['poste_id' => $inactif->id]), 'poste_id', 'poste désactivé');
        $this->refus($c(['jour' => '2026-02-31']), 'jour', 'date invalide');
        $this->refus($c(['jour' => now()->subDays(32)->toDateString()]), 'jour', 'trop ancienne');
        $this->refus($c(['jour' => now()->addDays(367)->toDateString()]), 'jour', 'trop lointaine');
        $this->refus($c(['heure_debut' => '25:00']), 'heure_debut', 'heure invalide');
        $this->refus($c(['heure_fin' => '8h']), 'heure_fin', 'heure mal écrite');
        $this->refus($c(['heure_fin' => '08:00']), 'heure_fin', 'début = fin');
        $this->refus($c(['observations' => str_repeat('o', 301)]), 'observations', 'observations longues');
        $this->refus($c(['agent_id' => $agentB->id]), 'agent_id', 'agent d’une autre société');
        $this->refus($c(['agent_id' => 999999999]), 'agent_id', 'agent inconnu');
        self::assertSame(0, Vacation030::query()->count(), 'aucune vacation après les refus');
    }

    // ---------------------------------------------------------------- règles d'affectation

    public function test_un_agent_inapte_ne_peut_pas_etre_affecte(): void
    {
        $c = fn (Agent030 $a, string $debut = '08:00', string $fin = '16:00', ?string $jour = null) => fn () => $this->creer((int) $a->id, $debut, $fin, $jour);
        app(AgentsGarde030::class)->changerStatut($this->direction, (int) $this->a2->id, 'suspendu');
        $this->refus($c($this->a2), 'agent_id', 'agent suspendu');
        $nouveau = $this->agent('Nouveau', 'Agent', ['date_entree' => now()->addDays(10)->toDateString()]);
        $this->refus($c($nouveau), 'agent_id', 'pas encore entré');
        $parti = $this->agent('Parti', 'Agent', ['date_entree' => now()->subYear()->toDateString()]);
        app(AgentsGarde030::class)->changerStatut($this->direction, (int) $parti->id, 'sorti');
        $this->refus($c($parti), 'agent_id', 'agent sorti');
        $expire = $this->agent('Expire', 'Bientôt', ['habilitation_jusqu_au' => $this->jours(2)]);
        $this->refus($c($expire), 'agent_id', 'habilitation expirée avant la vacation');
        $this->refus($c($expire, '22:00', '06:00', $this->jours(2)), 'agent_id', 'la nuit finit après l’expiration');
        $ok = $this->creer((int) $expire->id, '08:00', '16:00', $this->jours(2));
        self::assertSame((int) $expire->id, (int) $ok->agent_id, 'habilitation valable jusqu’au jour même de la fin : accepté');
        $e = $this->vac->conflitAgent((int) $expire->id, $this->jours(2).' 10:00:00', $this->jours(2).' 11:00:00');
        self::assertNotNull($e);
        self::assertSame(1, Vacation030::query()->where('agent_id', $expire->id)->count());
    }

    public function test_chevauchements_et_statuts_qui_liberent_lagent(): void
    {
        $premiere = $this->creer((int) $this->a1->id, '08:00', '16:00');
        $this->refus(fn () => $this->creer((int) $this->a1->id, '12:00', '20:00'), 'agent_id', 'chevauchement');
        $this->creer((int) $this->a1->id, '16:00', '20:00');              // plages qui se touchent : admis
        $this->creer((int) $this->a2->id, '12:00', '20:00');              // autre agent : admis
        $this->creer((int) $this->a1->id, '06:00', '08:00');              // juste avant : admis
        $this->refus(fn () => $this->creer((int) $this->a1->id, '07:00', '09:00'), 'agent_id', 'chevauche le début');
        $premiere->forceFill(['statut' => 'en_cours', 'arrivee_le' => $this->jour.' 08:00:00'])->save();
        $this->refus(fn () => $this->creer((int) $this->a1->id, '09:00', '10:00'), 'agent_id', 'vacation en cours');
        foreach (['terminee' => ['arrivee_le' => $this->jour.' 08:00:00', 'depart_le' => $this->jour.' 16:00:00'], 'absente' => [], 'annulee' => []] as $statut => $sup) {
            $premiere->forceFill(['statut' => $statut] + $sup)->save();
            $x = $this->creer((int) $this->a1->id, '09:00', '10:00');
            self::assertSame((int) $this->a1->id, (int) $x->agent_id, $statut.' ne bloque pas');
            $x->forceFill(['statut' => 'annulee'])->save();
        }
    }

    // ---------------------------------------------------------------- génération en série

    public function test_generation_en_serie_et_idempotence(): void
    {
        $lundi = \Carbon\CarbonImmutable::parse($this->jour)->next(\Carbon\CarbonImmutable::MONDAY)->toDateString();
        $dimanche = \Carbon\CarbonImmutable::parse($lundi)->addDays(6)->toDateString();
        $this->connecter($this->stock, $this->a);
        $d = ['poste_id' => $this->poste->id, 'du' => $lundi, 'au' => $dimanche, 'jours' => [1, 2, 3, 4, 5], 'heure_debut' => '18:00', 'heure_fin' => '06:00'];
        self::assertSame(['creees' => 10, 'existantes' => 0], $this->vac->generer($this->stock, $d), '5 jours × effectif requis de 2');
        $v = Vacation030::query()->orderBy('debut')->get();
        self::assertSame([10, 0], [$v->count(), $v->whereNotNull('agent_id')->count()]);
        self::assertSame(\Carbon\CarbonImmutable::parse($lundi)->addDay()->toDateString().' 06:00:00', (string) $v->first()->fin, 'vacation de nuit');
        self::assertSame(['creees' => 0, 'existantes' => 10], $this->vac->generer($this->stock, $d), 'rejouable sans doublon');
        self::assertSame(['creees' => 5, 'existantes' => 10], $this->vac->generer($this->stock, $d + ['nombre' => 3]), 'seul le manque est créé');
        $v->first()->forceFill(['statut' => 'annulee'])->save();
        self::assertSame(['creees' => 1, 'existantes' => 14], $this->vac->generer($this->stock, $d + ['nombre' => 3]), 'une vacation annulée ne compte plus');
        self::assertSame(4, DB::table('audit_log')->where('table_name', 'postes_garde_030')->where('row_id', $this->poste->id)->where('apres', 'like', '%generation%')->count());
    }

    public function test_generation_refusee_sans_effet_partiel(): void
    {
        $this->connecter($this->stock, $this->a);
        $ok = ['poste_id' => $this->poste->id, 'du' => $this->jour, 'au' => $this->jours(10), 'jours' => [1, 2, 3, 4, 5, 6, 7], 'heure_debut' => '08:00', 'heure_fin' => '16:00', 'nombre' => 1];
        $g = fn (array $sur) => fn () => $this->vac->generer($this->stock, $sur + $ok);
        $this->refus($g(['au' => now()->addDays(2)->toDateString()]), 'au', 'fin avant le début');
        $this->refus($g(['au' => $this->jours(3 + 62)]), 'au', 'plus de 62 jours');
        $this->refus($g(['jours' => []]), 'jours', 'aucun jour');
        $this->refus($g(['jours' => [8]]), 'jours', 'jour invalide');
        $this->refus($g(['nombre' => 0]), 'nombre', 'nombre nul');
        $this->refus($g(['nombre' => 21]), 'nombre', 'nombre trop grand');
        $this->refus($g(['heure_debut' => 'matin']), 'heure_debut', 'heure invalide');
        $this->refus($g(['poste_id' => 999999999]), 'poste_id', 'poste inconnu');
        $this->refus($g(['du' => 'bientôt']), 'du', 'date invalide');
        $this->refus($g(['du' => $this->jour, 'au' => $this->jours(3 + 61), 'nombre' => 20]), 'au', 'plus de 500 vacations');
        self::assertSame(0, Vacation030::query()->count(), 'transaction annulée : aucune vacation créée');
        self::assertSame(['creees' => 8, 'existantes' => 0], $this->vac->generer($this->stock, ['au' => $this->jours(10), 'du' => $this->jour, 'jours' => [1, 2, 3, 4, 5, 6, 7], 'nombre' => 1] + $ok));
    }

    // ---------------------------------------------------------------- affectation

    public function test_affectation_remplacement_et_desaffectation(): void
    {
        $v = $this->creer(null);
        $this->connecter($this->stock, $this->a);
        self::assertSame((int) $this->a1->id, (int) $this->vac->affecter($this->stock, (int) $v->id, (int) $this->a1->id)->agent_id);
        $this->vac->affecter($this->stock, (int) $v->id, (int) $this->a1->id);
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'vacations_030')->where('row_id', $v->id)->count(), 'création + une seule affectation : le geste sans changement n’est pas audité');
        self::assertSame((int) $this->a2->id, (int) $this->vac->affecter($this->stock, (int) $v->id, (int) $this->a2->id)->agent_id, 'remplacement');
        self::assertNull($this->vac->affecter($this->stock, (int) $v->id, null)->agent_id, 'remise à pourvoir');
        $autre = $this->creer((int) $this->a1->id, '10:00', '12:00');
        $this->refus(fn () => $this->vac->affecter($this->stock, (int) $v->id, (int) $this->a1->id), 'agent_id', 'chevauchement avec une autre vacation');
        $this->vac->affecter($this->stock, (int) $autre->id, (int) $this->a1->id); // se compare à lui-même : sans conflit
        $v->forceFill(['statut' => 'terminee', 'agent_id' => $this->a2->id, 'arrivee_le' => $this->jour.' 08:00:00', 'depart_le' => $this->jour.' 16:00:00'])->save();
        $this->refus(fn () => $this->vac->affecter($this->stock, (int) $v->id, (int) $this->a1->id), 'vacation', 'vacation terminée');
        try {
            $this->vac->affecter($this->stock, 999999999, null);
            self::fail('404 attendu');
        } catch (ModelNotFoundException) {
            self::addToAssertionCount(1);
        }
    }

    // ---------------------------------------------------------------- pointage

    public function test_pointage_arrivee_et_depart(): void
    {
        $debut = now()->subHour()->format('Y-m-d H:i:s');
        $v = $this->brute((int) $this->a1->id, $debut, now()->addHours(7)->format('Y-m-d H:i:s'));
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->vac->pointerDepart($this->stock, (int) $v->id), 'vacation', 'départ sans arrivée');
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $v->id, now()->addHours(2)->format('Y-m-d H:i')), 'instant', 'arrivée dans le futur');
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $v->id, now()->subHours(4)->format('Y-m-d H:i')), 'instant', 'plus de 2 h avant le début');
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $v->id, 'hier soir'), 'instant', 'format invalide');
        $a = $this->vac->pointerArrivee($this->stock, (int) $v->id, now()->subMinutes(50)->format('Y-m-d H:i'));
        self::assertSame(['en_cours', now()->subMinutes(50)->format('Y-m-d H:i:00')], [$a->statut, (string) $a->arrivee_le]);
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $v->id), 'vacation', 'déjà pointée');
        $this->refus(fn () => $this->vac->pointerDepart($this->stock, (int) $v->id, now()->subHours(3)->format('Y-m-d H:i')), 'instant', 'départ avant l’arrivée');
        $this->refus(fn () => $this->vac->pointerDepart($this->stock, (int) $v->id, now()->addHours(3)->format('Y-m-d H:i')), 'instant', 'départ dans le futur');
        $d = $this->vac->pointerDepart($this->stock, (int) $v->id);
        self::assertSame('terminee', $d->statut);
        self::assertNotNull($d->depart_le);
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'vacations_030')->where('row_id', $v->id)->count(), 'arrivée et départ audités');
        $this->refus(fn () => $this->vac->pointerDepart($this->stock, (int) $v->id), 'vacation', 'départ déjà pointé');
        $sans = $this->brute(null, now()->subHour()->format('Y-m-d H:i:s'), now()->addHours(2)->format('Y-m-d H:i:s'));
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $sans->id), 'vacation', 'pointage sans agent');
        $tard = $this->brute((int) $this->a2->id, now()->subHours(22)->format('Y-m-d H:i:s'), now()->subHours(14)->format('Y-m-d H:i:s'));
        $this->refus(fn () => $this->vac->pointerArrivee($this->stock, (int) $tard->id), 'instant', 'arrivée après la fin');
        $this->vac->pointerArrivee($this->stock, (int) $tard->id, now()->subHours(15)->format('Y-m-d H:i'));
        $this->refus(fn () => $this->vac->pointerDepart($this->stock, (int) $tard->id, now()->subMinutes(10)->format('Y-m-d H:i')), 'instant', 'départ plus de 12 h après la fin prévue');
    }

    // ---------------------------------------------------------------- absence, remplacement, annulation

    public function test_absence_avec_remplacant_dans_une_seule_transaction(): void
    {
        $v = $this->creer((int) $this->a1->id);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->vac->marquerAbsent($this->stock, (int) $v->id, 'ok'), 'motif', 'motif trop court');
        $this->refus(fn () => $this->vac->marquerAbsent($this->stock, (int) $v->id, 'Malade', (int) $this->a1->id), 'agent_id', 'remplaçant = absent');
        $this->connecter($this->direction, $this->a);
        app(AgentsGarde030::class)->changerStatut($this->direction, (int) $this->a2->id, 'suspendu');
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->vac->marquerAbsent($this->stock, (int) $v->id, 'Malade', (int) $this->a2->id), 'agent_id', 'remplaçant suspendu');
        self::assertSame('planifiee', $v->fresh()->statut, 'remplaçant refusé : l’absence n’est pas enregistrée non plus');
        self::assertSame(1, Vacation030::query()->count());
        $this->connecter($this->direction, $this->a);
        app(AgentsGarde030::class)->changerStatut($this->direction, (int) $this->a2->id, 'actif');
        $this->connecter($this->stock, $this->a);
        $nouvelle = $this->vac->marquerAbsent($this->stock, (int) $v->id, 'Malade', (int) $this->a2->id);
        self::assertSame(['absente', 'Malade'], [$v->fresh()->statut, $v->fresh()->observations]);
        self::assertSame([(int) $this->a2->id, (string) $v->debut, (string) $v->fin, 'planifiee'], [(int) $nouvelle->agent_id, (string) $nouvelle->debut, (string) $nouvelle->fin, $nouvelle->statut]);
        self::assertStringContainsString('Remplacement', (string) $nouvelle->observations);
        $b = $this->creer((int) $this->a1->id, '17:00', '19:00');
        self::assertNull($this->vac->marquerAbsent($this->stock, (int) $b->id, 'Congé exceptionnel'));
        $this->refus(fn () => $this->vac->marquerAbsent($this->stock, (int) $b->id, 'Déjà absent'), 'vacation', 'déjà absente');
        $ouverte = $this->creer(null, '05:00', '07:00');
        $this->refus(fn () => $this->vac->marquerAbsent($this->stock, (int) $ouverte->id, 'Sans agent'), 'vacation', 'vacation sans agent');
    }

    public function test_annulation(): void
    {
        $v = $this->creer((int) $this->a1->id);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->vac->annuler($this->stock, (int) $v->id, ''), 'motif', 'motif manquant');
        $this->vac->annuler($this->stock, (int) $v->id, 'Client : prestation suspendue');
        self::assertSame(['annulee', 'Client : prestation suspendue'], [$v->fresh()->statut, $v->fresh()->observations]);
        $this->refus(fn () => $this->vac->annuler($this->stock, (int) $v->id, 'Encore'), 'vacation', 'déjà annulée');
        $this->creer((int) $this->a1->id);
        $en = $this->brute((int) $this->a2->id, now()->subHour()->format('Y-m-d H:i:s'), now()->addHour()->format('Y-m-d H:i:s'), 'en_cours', ['arrivee_le' => now()->subHour()->format('Y-m-d H:i:s')]);
        $this->refus(fn () => $this->vac->annuler($this->stock, (int) $en->id, 'Trop tard'), 'vacation', 'vacation commencée');
    }

    // ---------------------------------------------------------------- vue hebdomadaire

    public function test_semaine_signale_a_pourvoir_non_pointee_retard_repos_et_surcharge(): void
    {
        $lundi = \Carbon\CarbonImmutable::parse($this->jour)->next(\Carbon\CarbonImmutable::MONDAY);
        $d = fn (int $n, string $h) => $lundi->addDays($n)->toDateString().' '.$h;
        $this->brute(null, $d(0, '08:00:00'), $d(0, '16:00:00'));                                           // à pourvoir
        $this->brute((int) $this->a1->id, $d(0, '18:00:00'), $d(1, '06:00:00'));                          // nuit
        $this->brute((int) $this->a1->id, $d(1, '12:00:00'), $d(1, '20:00:00'));                          // 6 h de repos : insuffisant
        $this->brute((int) $this->a1->id, $d(2, '12:00:00'), $d(2, '20:00:00'));                          // 16 h de repos : suffisant
        $this->brute((int) $this->a2->id, $d(0, '08:00:00'), $d(0, '16:00:00'), 'terminee', ['arrivee_le' => $d(0, '08:25:00'), 'depart_le' => $d(0, '16:00:00')]); // retard 25 min
        $this->brute((int) $this->a2->id, $d(3, '08:00:00'), $d(3, '16:00:00'), 'absente');                // l'absence ne compte pas dans les heures
        $this->brute((int) $this->a2->id, $d(4, '08:00:00'), $d(4, '16:00:00'), 'annulee');                // masquée
        foreach ([1, 2, 4, 5] as $n) {                                                                       // surcharge : 8 h + 4 × 12 h = 56 h
            $this->brute((int) $this->a2->id, $d($n, '08:00:00'), $d($n, '20:00:00'));
        }
        $this->connecter($this->direction, $this->a);
        $s = $this->vac->semaine($lundi->toDateString());
        $cellules = [];
        foreach ($s['postes'] as $p) {
            foreach ($p['jours'] as $jour) {
                array_push($cellules, ...$jour);
            }
        }
        $ouverte = array_values(array_filter($cellules, static fn ($c) => $c['a_pourvoir']));
        self::assertCount(1, $ouverte);
        $retard = array_values(array_filter($cellules, static fn ($c) => $c['en_retard']));
        self::assertSame([25], array_column($retard, 'retard_min'));
        $repos = array_values(array_filter($cellules, static fn ($c) => $c['repos_insuffisant']));
        self::assertSame([$d(1, '12:00:00')], array_column($repos, 'debut'), 'seule la vacation précédée de moins de 11 h de repos est signalée');
        self::assertSame(1, $s['totaux']['repos']);
        self::assertSame(1, $s['totaux']['absences']);
        self::assertSame(1, $s['totaux']['a_pourvoir']);
        self::assertSame(10, $s['totaux']['vacations'], 'les vacations annulées sont masquées');
        $surcharge = array_column($s['surcharge'], 'heures', 'nom');
        self::assertCount(1, $surcharge, 'seul l’agent qui dépasse 48 h est signalé');
        self::assertArrayHasKey('Marie Rabe', $surcharge);
        self::assertSame(56.0, $surcharge['Marie Rabe']);
        $filtre = $this->vac->semaine($lundi->toDateString(), null, (int) $this->a1->id);
        self::assertSame(3, $filtre['totaux']['vacations']);
        self::assertSame(0, $this->vac->semaine($lundi->addWeeks(3)->toDateString())['totaux']['vacations']);
    }

    public function test_vacation_non_pointee_apres_la_tolerance(): void
    {
        $this->brute((int) $this->a1->id, now()->subMinutes(30)->format('Y-m-d H:i:s'), now()->addHours(4)->format('Y-m-d H:i:s'));
        $this->brute((int) $this->a2->id, now()->subMinutes(5)->format('Y-m-d H:i:s'), now()->addHours(4)->format('Y-m-d H:i:s'));
        $this->brute((int) $this->a2->id, now()->subHours(10)->format('Y-m-d H:i:s'), now()->subHours(2)->format('Y-m-d H:i:s'));
        $this->connecter($this->direction, $this->a);
        $s = $this->vac->semaine(now()->subMinutes(30)->toDateString());
        self::assertSame(1, $s['totaux']['non_pointees'], 'en retard de plus de 15 min et vacation encore en cours ; la plus ancienne est déjà finie');
    }

    public function test_isolation_et_droits(): void
    {
        $v = $this->creer((int) $this->a1->id);
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, $this->vac->semaine($this->jour)['totaux']['vacations']);
        foreach ([fn () => $this->vac->annuler($this->directionB, (int) $v->id, 'Intrusion'), fn () => $this->vac->pointerArrivee($this->directionB, (int) $v->id)] as $action) {
            try {
                $action();
                self::fail('404 attendu');
            } catch (ModelNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        foreach ([$this->comptable, $this->lecteurGroupe, $intervenant] as $interdit) {
            $this->connecter($interdit, $this->a);
            foreach ([fn () => $this->vac->creer($interdit, ['poste_id' => $this->poste->id, 'jour' => $this->jour, 'heure_debut' => '08:00', 'heure_fin' => '09:00']),
                fn () => $this->vac->annuler($interdit, (int) $v->id, 'Sans droit'), fn () => $this->vac->affecter($interdit, (int) $v->id, null)] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        self::assertSame(1, Vacation030::query()->count());
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_du_planning(): void
    {
        $url = '/operations/garde/planning?date='.$this->jour;
        $corps = ['poste_id' => $this->poste->id, 'jour' => $this->jour, 'heure_debut' => '08:00', 'heure_fin' => '16:00', 'agent_id' => $this->a1->id, 'observations' => '<b>gras</b>'];
        $this->http($this->stock, $this->a)->get($url)->assertOk()->assertSee('Planning des vacations')->assertSee('Créer une vacation');
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations', ['heure_fin' => '08:00'] + $corps)->assertSessionHasErrors('heure_fin');
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations', $corps)->assertRedirect()->assertSessionHas('succes');
        $v = Vacation030::query()->firstOrFail();
        $page = $this->http($this->stock, $this->a)->get($url)->assertOk();
        $page->assertSee('Jean Rakoto')->assertSee('08:00–16:00')->assertSee('&lt;b&gt;gras&lt;/b&gt;', false)->assertDontSee('<b>gras</b>', false);
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations', $corps)->assertSessionHasErrors('agent_id');
        $r = $this->http($this->stock, $this->a)->post('/operations/garde/vacations/generer', ['poste_id' => $this->poste->id, 'du' => $this->jour, 'au' => $this->jours(5), 'jours' => [1, 2, 3, 4, 5, 6, 7], 'heure_debut' => '20:00', 'heure_fin' => '06:00', 'nombre' => 1]);
        $r->assertRedirect()->assertSessionHas('succes');
        self::assertSame(1 + 3, Vacation030::query()->count());
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$v->id.'/affecter', ['agent_id' => $this->a2->id, 'date' => $this->jour])->assertRedirect();
        self::assertSame((int) $this->a2->id, (int) $v->fresh()->agent_id);
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$v->id.'/absent', ['motif' => 'x'])->assertSessionHasErrors('motif');
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$v->id.'/absent', ['motif' => 'Malade', 'remplacant_id' => $this->a1->id, 'date' => $this->jour])->assertRedirect();
        self::assertSame('absente', $v->fresh()->statut);
        $encours = $this->brute((int) $this->a1->id, now()->subHour()->format('Y-m-d H:i:s'), now()->addHours(7)->format('Y-m-d H:i:s'));
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$encours->id.'/arrivee', ['instant' => now()->addHours(2)->format('Y-m-d\TH:i')])->assertSessionHasErrors('instant');
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$encours->id.'/arrivee', [])->assertRedirect()->assertSessionHas('succes');
        self::assertSame('en_cours', $encours->fresh()->statut);
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$encours->id.'/depart', [])->assertRedirect()->assertSessionHas('succes');
        self::assertSame('terminee', $encours->fresh()->statut);
        $annulable = Vacation030::query()->where('statut', 'planifiee')->whereNull('agent_id')->firstOrFail();
        $this->http($this->stock, $this->a)->post('/operations/garde/vacations/'.$annulable->id.'/annuler', ['motif' => 'Suspension du contrat'])->assertRedirect();
        self::assertSame('annulee', $annulable->fresh()->statut);

        $this->http($this->comptable, $this->a)->get($url)->assertOk()->assertDontSee('Créer une vacation');
        $this->http($this->comptable, $this->a)->post('/operations/garde/vacations', $corps)->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post('/operations/garde/vacations/generer', ['poste_id' => $this->poste->id])->assertForbidden();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $this->http($intervenant, $this->a)->post('/operations/garde/vacations/'.$v->id.'/annuler', ['motif' => 'Sans droit'])->assertForbidden();
        $this->http($this->directionB, $this->b)->post('/operations/garde/vacations/'.$v->id.'/annuler', ['motif' => 'Autre société'])->assertNotFound();
        $this->http($this->directionB, $this->b)->get($url)->assertOk()->assertDontSee('Jean Rakoto');
    }
}
