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
use App\Support\AccesGardiennage030;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class AgentsPostesGarde030FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private AgentsGarde030 $agents;
    private PostesGarde030 $postes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('030');
        foreach (['agents_030', 'postes_garde_030', 'vacations_030'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        $this->agents = app(AgentsGarde030::class);
        $this->postes = app(PostesGarde030::class);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function donneesAgent(array $sur = []): array
    {
        return $sur + ['matricule' => 'AG-'.bin2hex(random_bytes(3)), 'nom' => 'Rakoto', 'prenom' => 'Jean', 'telephone' => '034 12 345 67', 'qualification' => 'SSIAP 1',
            'habilitation_jusqu_au' => now()->addYear()->toDateString(), 'date_entree' => now()->subYear()->toDateString()];
    }

    private function donneesPoste(array $sur = []): array
    {
        return $sur + ['client_id' => $this->client, 'site_client_id' => $this->site, 'nom' => 'Poste principal', 'type' => 'gardiennage', 'effectif_requis' => 2, 'consignes' => 'Contrôler les badges.'];
    }

    private function vacationFuture(int $posteId, ?int $agentId): Vacation030
    {
        return Vacation030::query()->create(['poste_id' => $posteId, 'agent_id' => $agentId, 'debut' => now()->addDays(2)->setTime(8, 0)->format('Y-m-d H:i:s'),
            'fin' => now()->addDays(2)->setTime(16, 0)->format('Y-m-d H:i:s'), 'statut' => 'planifiee']);
    }

    // ---------------------------------------------------------------- agents

    public function test_creation_audit_et_modification_dun_agent(): void
    {
        $this->connecter($this->direction, $this->a);
        $a = $this->agents->creer($this->direction, $this->donneesAgent(['matricule' => 'AG-001']));
        self::assertSame(['actif', 'AG-001', $this->a], [$a->statut, $a->matricule, (int) $a->societe_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'agents_030')->where('row_id', $a->id)->where('action', 'create')->count());
        $m = $this->agents->modifier($this->direction, (int) $a->id, $this->donneesAgent(['matricule' => 'AG-001', 'qualification' => 'SSIAP 2', 'date_entree' => (string) $a->date_entree, 'habilitation_jusqu_au' => (string) $a->habilitation_jusqu_au]));
        self::assertSame('SSIAP 2', $m->qualification);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'agents_030')->where('row_id', $a->id)->where('action', 'update')->count());
        $this->agents->modifier($this->direction, (int) $a->id, $this->donneesAgent(['matricule' => 'AG-001', 'qualification' => 'SSIAP 2', 'date_entree' => (string) $a->date_entree, 'habilitation_jusqu_au' => (string) $a->habilitation_jusqu_au]));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'agents_030')->where('row_id', $a->id)->where('action', 'update')->count(), 'sans changement : pas d’audit');
    }

    public function test_validations_de_la_fiche_agent(): void
    {
        $this->connecter($this->direction, $this->a);
        $ex = $this->agents->creer($this->direction, $this->donneesAgent(['matricule' => 'AG-DUP']));
        $lie = $this->membre('stock', $this->a);
        $this->agents->creer($this->direction, $this->donneesAgent(['user_id' => $lie->id]));
        $autreSociete = $this->membre('stock', $this->b);
        $inactif = $this->membre('stock', $this->a);
        DB::table('users')->where('id', $inactif->id)->update(['actif' => 0]);
        $c = fn (array $sur) => fn () => $this->agents->creer($this->direction, $this->donneesAgent($sur));
        $this->refus($c(['matricule' => '']), 'matricule', 'matricule vide');
        $this->refus($c(['matricule' => str_repeat('A', 31)]), 'matricule', 'matricule long');
        $this->refus($c(['matricule' => 'AG-DUP']), 'matricule', 'matricule en double');
        $this->refus($c(['nom' => '']), 'nom', 'nom vide');
        $this->refus($c(['prenom' => str_repeat('x', 101)]), 'prenom', 'prénom long');
        $this->refus($c(['telephone' => 'appelez-moi']), 'telephone', 'téléphone');
        $this->refus($c(['user_id' => $autreSociete->id]), 'user_id', 'compte d’une autre société');
        $this->refus($c(['user_id' => $inactif->id]), 'user_id', 'compte inactif');
        $this->refus($c(['user_id' => $lie->id]), 'user_id', 'compte déjà lié');
        $this->refus($c(['qualification' => str_repeat('q', 201)]), 'qualification', 'qualification longue');
        $this->refus($c(['observations' => str_repeat('o', 501)]), 'observations', 'observations longues');
        $this->refus($c(['date_entree' => '2026-02-31']), 'date_entree', 'date invalide');
        $this->refus($c(['habilitation_jusqu_au' => 'demain']), 'habilitation_jusqu_au', 'habilitation invalide');
        $this->refus(fn () => $this->agents->modifier($this->direction, (int) $ex->id, $this->donneesAgent(['matricule' => 'AG-DUP', 'user_id' => $lie->id])), 'user_id', 'modification vers un compte déjà lié');
        self::assertSame(2, Agent030::query()->count());
    }

    public function test_changements_de_statut_et_vacations_a_reaffecter(): void
    {
        $this->connecter($this->direction, $this->a);
        $poste = $this->postes->creer($this->direction, $this->donneesPoste());
        $a = $this->agents->creer($this->direction, $this->donneesAgent());
        $v = $this->vacationFuture((int) $poste->id, (int) $a->id);
        $this->refus(fn () => $this->agents->changerStatut($this->direction, (int) $a->id, 'suspendu'), 'statut', 'vacation à venir');
        $this->refus(fn () => $this->agents->changerStatut($this->direction, (int) $a->id, 'sorti'), 'statut', 'sortie avec vacation');
        $this->refus(fn () => $this->agents->changerStatut($this->direction, (int) $a->id, 'actif'), 'statut', 'déjà actif');
        $this->refus(fn () => $this->agents->changerStatut($this->direction, (int) $a->id, 'inconnu'), 'statut', 'statut inconnu');
        $v->forceFill(['agent_id' => null])->save();
        $this->agents->changerStatut($this->direction, (int) $a->id, 'suspendu');
        self::assertSame('suspendu', $a->fresh()->statut);
        $this->agents->changerStatut($this->direction, (int) $a->id, 'actif');
        $this->refus(fn () => $this->agents->changerStatut($this->direction, (int) $a->id, 'sorti', now()->subYears(5)->toDateString()), 'date_sortie', 'sortie avant l’entrée');
        $this->agents->changerStatut($this->direction, (int) $a->id, 'sorti');
        $x = $a->fresh();
        self::assertSame(['sorti', now()->toDateString()], [$x->statut, (string) $x->date_sortie], 'date de sortie par défaut : aujourd’hui');
        $this->agents->changerStatut($this->direction, (int) $a->id, 'actif');
        self::assertNull($a->fresh()->date_sortie, 'la reprise efface la date de sortie');
    }

    public function test_habilitations_a_renouveler_liste_et_filtres(): void
    {
        $this->connecter($this->direction, $this->a);
        $expiree = $this->agents->creer($this->direction, $this->donneesAgent(['nom' => 'Expirée', 'habilitation_jusqu_au' => now()->subDays(3)->toDateString()]));
        $proche = $this->agents->creer($this->direction, $this->donneesAgent(['nom' => 'Proche', 'habilitation_jusqu_au' => now()->addDays(30)->toDateString()]));
        $this->agents->creer($this->direction, $this->donneesAgent(['nom' => 'Lointaine', 'habilitation_jusqu_au' => now()->addDays(31)->toDateString()]));
        $this->agents->creer($this->direction, $this->donneesAgent(['nom' => 'Sans', 'habilitation_jusqu_au' => null]));
        $sorti = $this->agents->creer($this->direction, $this->donneesAgent(['nom' => 'Sortie', 'habilitation_jusqu_au' => now()->subDays(10)->toDateString()]));
        $this->agents->changerStatut($this->direction, (int) $sorti->id, 'sorti');
        self::assertSame(['Expirée', 'Proche'], $this->agents->habilitationsProches()->pluck('nom')->all(), 'agents actifs, expirée d’abord, 30 jours inclus');
        self::assertSame(['Sortie'], $this->agents->liste(['statut' => 'sorti'])->pluck('nom')->all());
        self::assertSame(['Expirée'], $this->agents->liste(['q' => 'xpir'])->pluck('nom')->all());
        self::assertSame([], $this->agents->liste(['q' => '%'])->pluck('nom')->all(), 'jokers de recherche neutralisés');
        self::assertNotNull($expiree);
        self::assertNotNull($proche);
    }

    // ---------------------------------------------------------------- postes

    public function test_creation_et_validations_dun_poste(): void
    {
        $this->connecter($this->direction, $this->a);
        $autreClient = $this->nouveauClient($this->a, 'Autre client');
        $siteAutre = $this->nouveauSite($this->a, $autreClient);
        $contratAutre = $this->nouveauContrat($this->a, $autreClient);
        $clientB = $this->nouveauClient($this->b);
        $p = $this->postes->creer($this->direction, $this->donneesPoste());
        self::assertSame(['Poste principal', 1, 2], [$p->nom, (int) $p->actif, (int) $p->effectif_requis]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'postes_garde_030')->where('row_id', $p->id)->where('action', 'create')->count());
        $c = fn (array $sur) => fn () => $this->postes->creer($this->direction, $this->donneesPoste($sur));
        $this->refus($c(['client_id' => $clientB]), 'client_id', 'client d’une autre société');
        $this->refus($c(['client_id' => null]), 'client_id', 'client manquant');
        $this->refus($c(['nom' => 'Autre', 'site_client_id' => $siteAutre]), 'site_client_id', 'site d’un autre client');
        $this->refus($c(['nom' => 'Autre', 'contrat_id' => $contratAutre]), 'contrat_id', 'contrat d’un autre client');
        $this->refus($c(['nom' => '']), 'nom', 'nom vide');
        $this->refus($c(['nom' => str_repeat('n', 151)]), 'nom', 'nom long');
        $this->refus($c([]), 'nom', 'doublon pour le même client');
        $this->refus($c(['nom' => 'Autre', 'type' => 'magie']), 'type', 'type inconnu');
        $this->refus($c(['nom' => 'Autre', 'effectif_requis' => 0]), 'effectif_requis', 'effectif 0');
        $this->refus($c(['nom' => 'Autre', 'effectif_requis' => 51]), 'effectif_requis', 'effectif 51');
        $this->refus($c(['nom' => 'Autre', 'consignes' => str_repeat('c', 5001)]), 'consignes', 'consignes longues');
        $this->postes->creer($this->direction, $this->donneesPoste(['client_id' => $autreClient, 'site_client_id' => $siteAutre, 'contrat_id' => $contratAutre]));
        self::assertSame(2, PosteGarde030::query()->count(), 'le même nom est admis pour un autre client');
    }

    public function test_modification_client_immuable_et_desactivation_protegee(): void
    {
        $this->connecter($this->direction, $this->a);
        $autreClient = $this->nouveauClient($this->a, 'Autre client');
        $p = $this->postes->creer($this->direction, $this->donneesPoste());
        $this->refus(fn () => $this->postes->modifier($this->direction, (int) $p->id, $this->donneesPoste(['client_id' => $autreClient])), 'client_id', 'changement de client');
        $m = $this->postes->modifier($this->direction, (int) $p->id, $this->donneesPoste(['effectif_requis' => 4]));
        self::assertSame(4, (int) $m->effectif_requis);
        $v = $this->vacationFuture((int) $p->id, null);
        $this->refus(fn () => $this->postes->basculer($this->direction, (int) $p->id, false), 'poste', 'désactivation avec vacation planifiée');
        $v->forceFill(['statut' => 'annulee'])->save();
        $this->postes->basculer($this->direction, (int) $p->id, false);
        self::assertSame(0, (int) $p->fresh()->actif);
        $this->postes->basculer($this->direction, (int) $p->id, false);
        $this->postes->basculer($this->direction, (int) $p->id, true);
        self::assertSame(1, (int) $p->fresh()->actif);
        $liste = $this->postes->liste([]);
        self::assertSame(['Poste principal'], $liste->pluck('nom')->all());
        $this->vacationFuture((int) $p->id, null);
        self::assertSame(1, (int) $this->postes->liste([])->first()->vacations_a_venir);
        self::assertSame([], $this->postes->liste(['actif' => '0'])->pluck('nom')->all());
        self::assertSame(['Poste principal'], $this->postes->liste(['actif' => '1', 'q' => 'hôtel'])->pluck('nom')->all());
    }

    public function test_contraintes_sql(): void
    {
        $this->connecter($this->direction, $this->a);
        $base = ['societe_id' => $this->a, 'client_id' => $this->client, 'nom' => 'P', 'effectif_requis' => 1, 'created_at' => now(), 'updated_at' => now()];
        DB::table('postes_garde_030')->insert($base);
        $cas = ['doublon de nom' => fn () => DB::table('postes_garde_030')->insert($base),
            'effectif nul' => fn () => DB::table('postes_garde_030')->insert(['nom' => 'Q', 'effectif_requis' => 0] + $base),
            'agent : sortie avant entrée' => fn () => DB::table('agents_030')->insert(['societe_id' => $this->a, 'matricule' => 'X', 'nom' => 'n', 'prenom' => 'p', 'date_entree' => '2026-05-01', 'date_sortie' => '2026-04-01', 'statut' => 'sorti', 'created_at' => now(), 'updated_at' => now()]),
            'agent sorti sans date' => fn () => DB::table('agents_030')->insert(['societe_id' => $this->a, 'matricule' => 'Y', 'nom' => 'n', 'prenom' => 'p', 'date_entree' => '2026-05-01', 'statut' => 'sorti', 'created_at' => now(), 'updated_at' => now()]),
            'vacation : fin avant début' => fn () => DB::table('vacations_030')->insert(['societe_id' => $this->a, 'poste_id' => DB::table('postes_garde_030')->value('id'), 'debut' => '2026-05-01 10:00:00', 'fin' => '2026-05-01 09:00:00', 'created_at' => now(), 'updated_at' => now()]),
            'vacation de plus de 24 h' => fn () => DB::table('vacations_030')->insert(['societe_id' => $this->a, 'poste_id' => DB::table('postes_garde_030')->value('id'), 'debut' => '2026-05-01 10:00:00', 'fin' => '2026-05-02 10:01:00', 'created_at' => now(), 'updated_at' => now()]),
            'départ sans arrivée' => fn () => DB::table('vacations_030')->insert(['societe_id' => $this->a, 'poste_id' => DB::table('postes_garde_030')->value('id'), 'debut' => '2026-05-01 08:00:00', 'fin' => '2026-05-01 16:00:00', 'depart_le' => '2026-05-01 16:00:00', 'created_at' => now(), 'updated_at' => now()]),
            'départ avant arrivée' => fn () => DB::table('vacations_030')->insert(['societe_id' => $this->a, 'poste_id' => DB::table('postes_garde_030')->value('id'), 'debut' => '2026-05-01 08:00:00', 'fin' => '2026-05-01 16:00:00', 'arrivee_le' => '2026-05-01 09:00:00', 'depart_le' => '2026-05-01 08:00:00', 'created_at' => now(), 'updated_at' => now()])];
        foreach ($cas as $nom => $action) {
            try {
                $action();
                self::fail('Contrainte attendue : '.$nom);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- droits et isolation

    public function test_matrice_des_droits(): void
    {
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $lecteur = $this->membre('lecteur', $this->a);
        // Un prestataire en mandat COMPTABLE reçoit dans cette société des lignes de rôle « comptable » : sans le filtre sur les accès
        // dérivés, il verrait les données personnelles des agents.
        $prestataireCompta = $this->membre('comptable', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'comptabilite');
        self::assertTrue(DB::table('user_societes')->where('user_id', $prestataireCompta->id)->where('societe_id', $this->a)->where('role', 'comptable')->whereNotNull('mandat_id')->exists(), 'précondition : accès dérivé créé');
        $attendu = ['direction' => [$this->direction, true, true, true], 'stock' => [$this->stock, true, false, true], 'comptable' => [$this->comptable, true, false, false],
            'lecteur direct' => [$lecteur, true, false, false], 'accès groupe lecture' => [$this->lecteurGroupe, true, false, false], 'accès groupe complet' => [$this->admin, true, true, true],
            'prestataire en mandat intervention' => [$intervenant, false, false, false], 'prestataire en mandat comptabilité' => [$prestataireCompta, false, false, false]];
        foreach ($attendu as $nom => [$u, $voir, $gerer, $planifier]) {
            $this->connecter($u, $this->a);
            self::assertSame([$voir, $gerer, $planifier], [AccesGardiennage030::voir($u), AccesGardiennage030::gerer($u), AccesGardiennage030::planifier($u)], $nom);
        }
        $this->connecter($this->directionB, $this->a);
        self::assertSame([false, false, false], [AccesGardiennage030::voir($this->directionB), AccesGardiennage030::gerer($this->directionB), AccesGardiennage030::planifier($this->directionB)], 'direction d’une autre société');
        self::assertFalse(AccesGardiennage030::voir(null));
        foreach ([$this->stock, $this->comptable, $this->lecteurGroupe, $intervenant, $prestataireCompta] as $interdit) {
            $this->connecter($interdit, $this->a);
            foreach ([fn () => $this->agents->creer($interdit, $this->donneesAgent()), fn () => $this->postes->creer($interdit, $this->donneesPoste()),
                fn () => $this->agents->changerStatut($interdit, 1, 'sorti')] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        self::assertSame(0, Agent030::query()->count());
    }

    public function test_isolation_entre_societes(): void
    {
        $this->connecter($this->direction, $this->a);
        $a = $this->agents->creer($this->direction, $this->donneesAgent(['matricule' => 'AG-A']));
        $p = $this->postes->creer($this->direction, $this->donneesPoste());
        $this->connecter($this->directionB, $this->b);
        self::assertSame([0, 0], [Agent030::query()->count(), PosteGarde030::query()->count()]);
        $b = $this->agents->creer($this->directionB, $this->donneesAgent(['matricule' => 'AG-A']));
        self::assertSame($this->b, (int) $b->societe_id, 'même matricule admis dans une autre société');
        foreach ([fn () => $this->agents->changerStatut($this->directionB, (int) $a->id, 'sorti'), fn () => $this->postes->basculer($this->directionB, (int) $p->id, false),
            fn () => $this->agents->modifier($this->directionB, (int) $a->id, $this->donneesAgent())] as $action) {
            try {
                $action();
                self::fail('404 attendu');
            } catch (ModelNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertNotNull(app(VacationsGarde030::class));
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_agents_et_postes(): void
    {
        $corps = $this->donneesAgent(['matricule' => 'AG-HTTP', 'nom' => '<script>alert(1)</script>']);
        $this->http($this->direction, $this->a)->get('/operations/garde')->assertOk()->assertSee('Gardiennage — effectifs et présence');
        $this->http($this->direction, $this->a)->get('/operations/garde/agents/nouveau')->assertOk()->assertSee('Nouvel agent');
        $this->http($this->direction, $this->a)->post('/operations/garde/agents', ['matricule' => ''] + $corps)->assertSessionHasErrors('matricule');
        $this->http($this->direction, $this->a)->post('/operations/garde/agents', $corps)->assertRedirect('/operations/garde/agents');
        $a = Agent030::query()->where('matricule', 'AG-HTTP')->firstOrFail();
        $this->http($this->direction, $this->a)->get('/operations/garde/agents')->assertOk()->assertSee('AG-HTTP')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->http($this->direction, $this->a)->get('/operations/garde/agents/'.$a->id.'/modifier')->assertOk();
        $this->http($this->direction, $this->a)->put('/operations/garde/agents/'.$a->id, ['qualification' => 'SST'] + $corps)->assertRedirect('/operations/garde/agents');
        self::assertSame('SST', $a->fresh()->qualification);
        $this->http($this->direction, $this->a)->post('/operations/garde/agents/'.$a->id.'/statut', ['statut' => 'suspendu'])->assertRedirect('/operations/garde/agents');
        self::assertSame('suspendu', $a->fresh()->statut);
        $this->http($this->direction, $this->a)->post('/operations/garde/postes', $this->donneesPoste(['nom' => '']))->assertSessionHasErrors('nom');
        $this->http($this->direction, $this->a)->post('/operations/garde/postes', $this->donneesPoste())->assertRedirect('/operations/garde/postes');
        $p = PosteGarde030::query()->firstOrFail();
        $this->http($this->direction, $this->a)->get('/operations/garde/postes')->assertOk()->assertSee('Poste principal');
        $this->http($this->direction, $this->a)->get('/operations/garde/postes/'.$p->id.'/modifier')->assertOk();
        $this->http($this->direction, $this->a)->post('/operations/garde/postes/'.$p->id.'/bascule', ['actif' => 0])->assertRedirect('/operations/garde/postes');
        self::assertSame(0, (int) $p->fresh()->actif);

        $this->http($this->stock, $this->a)->get('/operations/garde/agents')->assertOk()->assertDontSee('Nouvel agent');
        $this->http($this->stock, $this->a)->post('/operations/garde/agents', $this->donneesAgent())->assertForbidden();
        $this->http($this->comptable, $this->a)->post('/operations/garde/postes', $this->donneesPoste(['nom' => 'X']))->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post('/operations/garde/agents/'.$a->id.'/statut', ['statut' => 'actif'])->assertForbidden();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $prestataireCompta = $this->membre('comptable', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'comptabilite');
        foreach (['/operations/garde', '/operations/garde/agents', '/operations/garde/postes', '/operations/garde/planning', '/operations/garde/rapport', '/operations/garde/rapport?format=csv'] as $url) {
            $this->http($intervenant, $this->a)->get($url)->assertForbidden();
            $this->http($prestataireCompta, $this->a)->get($url)->assertForbidden();
        }
        $this->http($this->directionB, $this->b)->get('/operations/garde/agents/'.$a->id.'/modifier')->assertNotFound();
        $this->http($this->directionB, $this->b)->post('/operations/garde/agents/'.$a->id.'/statut', ['statut' => 'actif'])->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/operations/garde/agents')->assertOk()->assertDontSee('AG-HTTP');
    }
}
