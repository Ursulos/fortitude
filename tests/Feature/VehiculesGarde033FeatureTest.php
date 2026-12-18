<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Models\SortieVehicule033;
use App\Models\Vehicule033;
use App\Services\AgentsGarde030;
use App\Services\ExportMainCourante033;
use App\Services\IncidentsGarde031;
use App\Services\PostesGarde030;
use App\Services\SortiesVehicules033;
use App\Services\VehiculesGarde033;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class VehiculesGarde033FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private VehiculesGarde033 $flotte;
    private SortiesVehicules033 $sorties;
    private Agent030 $agent1;
    private Agent030 $agent2;
    private PosteGarde030 $poste;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('033');
        $this->flotte = app(VehiculesGarde033::class);
        $this->sorties = app(SortiesVehicules033::class);
        $this->connecter($this->direction, $this->a);
        $this->poste = app(PostesGarde030::class)->creer($this->direction, ['client_id' => $this->client, 'nom' => 'Poste test 033', 'type' => 'gardiennage', 'effectif_requis' => 1]);
        $agents = app(AgentsGarde030::class);
        $this->agent1 = $agents->creer($this->direction, ['matricule' => 'AG-33-1', 'nom' => 'Rakoto', 'prenom' => 'Jean', 'date_entree' => '2025-01-01']);
        $this->agent2 = $agents->creer($this->direction, ['matricule' => 'AG-33-2', 'nom' => 'Rabe', 'prenom' => 'Paul', 'date_entree' => '2025-01-01']);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function vehicule(array $sur = []): Vehicule033
    {
        $this->connecter($this->direction, $this->a);

        return $this->flotte->creer($this->direction, $sur + ['immatriculation' => '1234 TAB', 'libelle' => 'Pick-up patrouille 1', 'type' => 'patrouille', 'kilometrage' => 1000,
            'assurance_jusqu_au' => now()->addMonths(6)->toDateString(), 'visite_technique_jusqu_au' => now()->addMonths(6)->toDateString()]);
    }

    private function sortie(Vehicule033 $v, ?Agent030 $agent = null, array $sur = [], $acteur = null): SortieVehicule033
    {
        $acteur ??= $this->stock;
        $this->connecter($acteur, $this->a);

        return $this->sorties->demarrer($acteur, $sur + ['vehicule_id' => $v->id, 'agent_id' => ($agent ?? $this->agent1)->id, 'motif' => 'patrouille', 'objet' => 'Ronde de nuit secteur nord']);
    }

    // ---------------------------------------------------------------- flotte

    public function test_creation_normalise_l_immatriculation_et_audite(): void
    {
        $v = $this->vehicule(['immatriculation' => ' 1234 tab ']);
        self::assertSame('1234 TAB', $v->immatriculation);
        self::assertSame('actif', $v->statut);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'vehicules_033')->where('row_id', $v->id)->where('action', 'create')->count());
    }

    public function test_validations_de_la_fiche_vehicule(): void
    {
        $this->vehicule();
        $c = fn (array $sur) => fn () => $this->flotte->creer($this->direction, $sur + ['immatriculation' => '9999 ZZ', 'libelle' => 'Test', 'type' => 'patrouille', 'kilometrage' => 0]);
        $this->refus($c(['immatriculation' => '1234 tab']), 'immatriculation', 'doublon insensible à la casse');
        $this->refus($c(['immatriculation' => '*']), 'immatriculation', 'immatriculation invalide');
        $this->refus($c(['libelle' => '']), 'libelle', 'libellé vide');
        $this->refus($c(['type' => 'tank']), 'type', 'type inconnu');
        $this->refus($c(['kilometrage' => '-5']), 'kilometrage', 'kilométrage négatif');
        $this->refus($c(['kilometrage' => '3000000']), 'kilometrage', 'kilométrage hors limites');
        $this->refus($c(['assurance_jusqu_au' => '31/12/2027']), 'assurance_jusqu_au', 'date mal formée');
        $this->refus($c(['entretien_prevu_le' => '2027-02-30']), 'entretien_prevu_le', 'date inexistante');
    }

    public function test_la_meme_immatriculation_est_possible_dans_deux_societes(): void
    {
        $this->vehicule();
        $this->connecter($this->directionB, $this->b);
        $vB = $this->flotte->creer($this->directionB, ['immatriculation' => '1234 TAB', 'libelle' => 'Autre société', 'type' => 'autre', 'kilometrage' => 0]);
        self::assertSame($this->b, (int) $vB->societe_id);
        $this->connecter($this->direction, $this->a);
        self::assertSame(1, Vehicule033::query()->count());
    }

    public function test_seule_la_direction_gere_la_flotte(): void
    {
        foreach ([$this->stock, $this->comptable] as $acteur) {
            $this->connecter($acteur, $this->a);
            try {
                $this->flotte->creer($acteur, ['immatriculation' => '5555 XX', 'libelle' => 'Intrus', 'type' => 'autre', 'kilometrage' => 0]);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        self::assertSame(0, DB::table('vehicules_033')->where('immatriculation', '5555 XX')->count());
    }

    public function test_alertes_d_echeance_et_d_entretien(): void
    {
        $v = $this->vehicule(['assurance_jusqu_au' => now()->subDay()->toDateString(), 'visite_technique_jusqu_au' => now()->addDays(10)->toDateString(),
            'entretien_prevu_le' => now()->addDays(90)->toDateString(), 'entretien_prevu_km' => 1500, 'kilometrage' => 1000]);
        $a = collect($this->flotte->alertes($v))->keyBy('code');
        self::assertSame('expiree', $a['assurance']['niveau']);
        self::assertSame('proche', $a['visite']['niveau']);
        self::assertArrayNotHasKey('entretien', $a->all());
        self::assertSame('proche', $a['entretien_km']['niveau']);
        $v->forceFill(['kilometrage' => 1600])->save();
        self::assertSame('expiree', collect($this->flotte->alertes($v->fresh()))->keyBy('code')['entretien_km']['niveau']);
        $v->forceFill(['statut' => 'retire'])->save();
        self::assertSame([], $this->flotte->alertes($v->fresh()));
    }

    // ---------------------------------------------------------------- sorties

    public function test_sortie_demarrage_et_droits(): void
    {
        $v = $this->vehicule();
        $s = $this->sortie($v, null, ['poste_id' => $this->poste->id, 'km_depart' => 1050]);
        self::assertSame(['en_cours', 1, 1050, $this->a], [$s->statut, (int) $s->ouverte, (int) $s->km_depart, (int) $s->societe_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'sorties_vehicule_033')->where('row_id', $s->id)->where('action', 'create')->count());
        self::assertSame(1, (int) $this->flotte->liste([])->first()->en_mission);

        $v2 = $this->vehicule(['immatriculation' => '2222 TAB', 'libelle' => 'Second']);
        foreach ([$this->comptable] as $acteur) {
            $this->connecter($acteur, $this->a);
            try {
                $this->sorties->demarrer($acteur, ['vehicule_id' => $v2->id, 'agent_id' => $this->agent2->id, 'motif' => 'patrouille', 'objet' => 'Tentative']);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_regles_de_depart(): void
    {
        $v = $this->vehicule();
        $this->sortie($v);
        $c = fn (array $sur, ?Vehicule033 $veh = null) => fn () => $this->sorties->demarrer($this->stock, $sur + ['vehicule_id' => ($veh ?? $v)->id, 'agent_id' => $this->agent2->id, 'motif' => 'patrouille', 'objet' => 'Sortie de test']);
        $this->refus($c([]), 'vehicule_id', 'véhicule déjà en sortie');

        $libre = $this->vehicule(['immatriculation' => '3333 TAB', 'libelle' => 'Libre']);
        $this->connecter($this->stock, $this->a);
        $this->refus($c(['agent_id' => $this->agent1->id], $libre), 'agent_id', 'conducteur déjà en sortie');
        $this->refus($c(['agent_id' => ''], $libre), 'agent_id', 'conducteur obligatoire');
        $this->refus($c(['agent_id' => 999999999], $libre), 'agent_id', 'conducteur inconnu');
        $this->refus($c(['motif' => 'course'], $libre), 'motif', 'motif inconnu');
        $this->refus($c(['objet' => 'ab'], $libre), 'objet', 'objet trop court');
        $this->refus($c(['km_depart' => 500], $libre), 'km_depart', 'km inférieur au relevé');
        $this->refus($c(['km_depart' => 'abc'], $libre), 'km_depart', 'km invalide');
        $this->refus($c(['depart_le' => now()->addHours(3)->format('Y-m-d H:i:s')], $libre), 'depart_le', 'départ futur');
        $this->refus($c(['depart_le' => now()->subHours(49)->format('Y-m-d H:i:s')], $libre), 'depart_le', 'départ trop ancien');
        $this->refus($c(['depart_le' => 'hier'], $libre), 'depart_le', 'date invalide');
        $this->refus($c(['poste_id' => 999999999], $libre), 'poste_id', 'poste inconnu');
        $this->refus($c(['incident_id' => 999999999], $libre), 'incident_id', 'incident inconnu');

        $agents = app(AgentsGarde030::class);
        $this->connecter($this->direction, $this->a);
        $agents->changerStatut($this->direction, $this->agent2->id, 'suspendu');
        $this->connecter($this->stock, $this->a);
        $this->refus($c([], $libre), 'agent_id', 'conducteur suspendu');
    }

    public function test_vehicule_inutilisable_ne_sort_pas(): void
    {
        $assureExpire = $this->vehicule(['immatriculation' => '4444 TAB', 'libelle' => 'Assurance échue', 'assurance_jusqu_au' => now()->subDay()->toDateString()]);
        $visiteExpiree = $this->vehicule(['immatriculation' => '5555 TAB', 'libelle' => 'Visite échue', 'visite_technique_jusqu_au' => now()->subDays(3)->toDateString()]);
        $maintenance = $this->vehicule(['immatriculation' => '6666 TAB', 'libelle' => 'Au garage']);
        $this->flotte->changerStatut($this->direction, $maintenance->id, 'maintenance');
        $c = fn (Vehicule033 $veh) => fn () => $this->sorties->demarrer($this->stock, ['vehicule_id' => $veh->id, 'agent_id' => $this->agent1->id, 'motif' => 'patrouille', 'objet' => 'Sortie de test']);
        $this->connecter($this->stock, $this->a);
        $this->refus($c($assureExpire), 'vehicule_id', 'assurance échue');
        $this->refus($c($visiteExpiree), 'vehicule_id', 'visite technique échue');
        $this->refus($c($maintenance), 'vehicule_id', 'en maintenance');
        self::assertSame(0, SortieVehicule033::query()->count());
    }

    public function test_la_base_interdit_deux_sorties_ouvertes(): void
    {
        $v = $this->vehicule();
        $s = $this->sortie($v);
        $this->expectException(QueryException::class);
        DB::table('sorties_vehicule_033')->insert(['societe_id' => $this->a, 'vehicule_id' => $v->id, 'agent_id' => $this->agent2->id, 'motif' => 'autre', 'objet' => 'Doublon',
            'depart_le' => now()->format('Y-m-d H:i:s'), 'km_depart' => (int) $s->km_depart, 'statut' => 'en_cours', 'ouverte' => 1]);
    }

    public function test_retour_met_a_jour_le_kilometrage(): void
    {
        $v = $this->vehicule();
        $s = $this->sortie($v, null, ['km_depart' => 1000, 'depart_le' => now()->subHours(3)->format('Y-m-d H:i:s')]);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 900]), 'km_retour', 'retour sous le départ');
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 5000]), 'km_retour', 'distance incohérente');
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, []), 'km_retour', 'km obligatoire');
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 1100, 'retour_le' => now()->subHours(5)->format('Y-m-d H:i:s')]), 'retour_le', 'retour avant départ');
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 1100, 'retour_le' => now()->addHours(2)->format('Y-m-d H:i:s')]), 'retour_le', 'retour futur');

        $fin = $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 1120, 'observations' => 'RAS']);
        self::assertSame(['terminee', 1120], [$fin->statut, (int) $fin->km_retour]);
        self::assertNull($fin->ouverte);
        self::assertSame(1120, (int) Vehicule033::query()->findOrFail($v->id)->kilometrage);
        $this->refus(fn () => $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 1130]), 'statut', 'déjà terminée');

        $suivante = $this->sortie($v, null, ['km_depart' => 1120]);
        self::assertSame('en_cours', $suivante->statut);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->sorties->demarrer($this->stock, ['vehicule_id' => $v->id, 'agent_id' => $this->agent2->id, 'motif' => 'patrouille', 'objet' => 'Sortie de test', 'km_depart' => 1000]), 'vehicule_id', 'déjà en sortie');
    }

    public function test_annulation_exige_un_motif_et_garde_le_kilometrage(): void
    {
        $v = $this->vehicule();
        $s = $this->sortie($v);
        $this->connecter($this->stock, $this->a);
        $this->refus(fn () => $this->sorties->annuler($this->stock, $s->id, ' '), 'motif_annulation', 'motif obligatoire');
        $a = $this->sorties->annuler($this->stock, $s->id, 'Sortie reportée');
        self::assertSame('annulee', $a->statut);
        self::assertNull($a->ouverte);
        self::assertStringContainsString('Sortie reportée', (string) $a->observations);
        self::assertSame(1000, (int) Vehicule033::query()->findOrFail($v->id)->kilometrage);
        $this->refus(fn () => $this->sorties->annuler($this->stock, $s->id, 'encore'), 'statut', 'déjà annulée');
    }

    public function test_changement_d_etat_refuse_pendant_une_sortie(): void
    {
        $v = $this->vehicule();
        $this->sortie($v);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->flotte->changerStatut($this->direction, $v->id, 'maintenance'), 'statut', 'sortie en cours');
        $this->refus(fn () => $this->flotte->modifier($this->direction, $v->id, ['immatriculation' => '1234 TAB', 'libelle' => 'Pick-up patrouille 1', 'type' => 'patrouille', 'kilometrage' => 2000]), 'kilometrage', 'km pendant sortie');
    }

    public function test_isolation_entre_societes(): void
    {
        $v = $this->vehicule();
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, Vehicule033::query()->count());
        $agentB = app(AgentsGarde030::class)->creer($this->directionB, ['matricule' => 'AG-B', 'nom' => 'Autre', 'prenom' => 'Soc', 'date_entree' => '2025-01-01']);
        $this->refus(fn () => $this->sorties->demarrer($this->directionB, ['vehicule_id' => $v->id, 'agent_id' => $agentB->id, 'motif' => 'autre', 'objet' => 'Véhicule voisin']), 'vehicule_id', 'véhicule d’une autre société');
    }

    public function test_indicateurs_de_la_flotte(): void
    {
        $v1 = $this->vehicule();
        $this->vehicule(['immatriculation' => '7777 TAB', 'libelle' => 'Échue', 'assurance_jusqu_au' => now()->subDay()->toDateString()]);
        $s = $this->sortie($v1, null, ['km_depart' => 1000, 'depart_le' => now()->subHour()->format('Y-m-d H:i:s')]);
        $this->connecter($this->stock, $this->a);
        $i = $this->flotte->indicateurs();
        self::assertSame([2, 2, 1, 0, 1, 0], [$i['total'], $i['actifs'], $i['en_mission'], $i['maintenance'], $i['alertes'], $i['km_mois']]);
        $this->sorties->terminer($this->stock, $s->id, ['km_retour' => 1042]);
        $i = $this->flotte->indicateurs();
        self::assertSame([0, 42], [$i['en_mission'], $i['km_mois']]);
    }

    // ---------------------------------------------------------------- export de la main courante

    private function incident(array $sur = []): void
    {
        $this->connecter($this->stock, $this->a);
        app(IncidentsGarde031::class)->declarer($this->stock, $sur + ['poste_id' => $this->poste->id, 'survenu_le' => now()->subHour()->format('Y-m-d H:i:s'), 'type' => 'intrusion',
            'gravite' => 'mineure', 'description' => 'Portail forcé pendant la ronde.']);
    }

    public function test_export_csv_filtre_protege_les_formules_et_journalise(): void
    {
        $this->incident(['description' => '=HYPERLINK("http://exemple.invalid")'."\n".'deuxième ligne']);
        $this->incident(['type' => 'vol', 'gravite' => 'critique', 'description' => 'Vol de matériel au dépôt.', 'mesures_prises' => 'Plainte déposée.']);
        $r = $this->http($this->stock, $this->a)->get('/operations/garde/incidents-export');
        $r->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        self::assertStringContainsString('attachment; filename="main-courante-', (string) $r->headers->get('Content-Disposition'));
        $csv = $r->getContent();
        self::assertStringStartsWith("\xEF\xBB\xBFN°;Survenu le;Poste;Client;Type;Gravité;Statut;Agent;Description;Mesures prises;Clos le;Ticket", $csv);
        self::assertStringContainsString('"\'=HYPERLINK(""http://exemple.invalid"") / deuxième ligne"', $csv);
        self::assertStringContainsString('"Poste test 033"', $csv);
        self::assertCount(3, array_filter(explode("\r\n", $csv), static fn ($l) => $l !== ''));

        $filtre = $this->http($this->stock, $this->a)->get('/operations/garde/incidents-export?type=vol')->getContent();
        self::assertStringContainsString('Vol de matériel', $filtre);
        self::assertStringNotContainsString('HYPERLINK', $filtre);
        $evenement = DB::table('security_events')->where('event_type', 'export.main_courante')->orderByDesc('id')->first();
        self::assertSame($this->a, (int) $evenement->societe_id);
        self::assertSame($this->stock->id, (int) $evenement->user_id);
        self::assertSame(1, json_decode((string) $evenement->metadata, true)['lignes']);
    }

    public function test_export_limite_a_la_societe_active_et_refuse_les_filtres_invalides(): void
    {
        $this->incident();
        $this->http($this->directionB, $this->b)->get('/operations/garde/incidents-export')->assertOk();
        $csvB = $this->http($this->directionB, $this->b)->get('/operations/garde/incidents-export')->getContent();
        self::assertStringNotContainsString('Portail forcé', $csvB);
        $this->http($this->directionB, $this->a)->get('/operations/garde/incidents-export')->assertForbidden();
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents-export?type=ovni')->assertSessionHasErrors('type');
        $this->http($this->stock, $this->a)->get('/operations/garde/incidents-export?du=hier')->assertSessionHasErrors('du');
    }

    public function test_export_service_borne_le_nombre_de_lignes(): void
    {
        self::assertSame(10000, ExportMainCourante033::LIGNES_MAX);
    }

    // ---------------------------------------------------------------- écrans

    public function test_ecrans_vehicules_sorties_tableau_et_main_courante(): void
    {
        $v = $this->vehicule(['assurance_jusqu_au' => now()->addDays(5)->toDateString()]);
        $this->sortie($v);
        $this->http($this->direction, $this->a)->get('/operations/garde/vehicules')->assertOk()->assertSee('1234 TAB')->assertSee('Assurance')->assertSee('Nouveau véhicule');
        $this->http($this->direction, $this->a)->get('/operations/garde/vehicules/nouveau')->assertOk();
        $this->http($this->direction, $this->a)->get("/operations/garde/vehicules/{$v->id}/modifier")->assertOk()->assertSee('1234 TAB');
        $this->http($this->stock, $this->a)->get('/operations/garde/sorties')->assertOk()->assertSee('Ronde de nuit secteur nord')->assertSee('Enregistrer une sortie');
        $this->http($this->direction, $this->a)->get('/operations/garde')->assertOk()->assertSee('Échéances à traiter')->assertSee('Véhicules');
        $this->http($this->direction, $this->a)->get('/operations/garde/incidents')->assertOk()->assertSee('Exporter (CSV)');

        $lecteur = $this->membre('lecteur', $this->a);
        $this->http($lecteur, $this->a)->get('/operations/garde/vehicules')->assertOk()->assertDontSee('Nouveau véhicule');
        $this->http($lecteur, $this->a)->get('/operations/garde/sorties')->assertOk()->assertDontSee('Enregistrer une sortie');
        $this->http($lecteur, $this->a)->get('/operations/garde/vehicules/nouveau')->assertForbidden();
    }

    public function test_formulaires_http(): void
    {
        $this->http($this->stock, $this->a)->post('/operations/garde/vehicules', ['immatriculation' => '8888 TAB', 'libelle' => 'Intrus', 'type' => 'autre', 'kilometrage' => 0])->assertForbidden();
        $this->http($this->direction, $this->a)->post('/operations/garde/vehicules', ['immatriculation' => '8888 tab', 'libelle' => 'Camion', 'type' => 'remorquage', 'kilometrage' => 10])
            ->assertRedirect(route('operations.garde.vehicules'));
        $v = Vehicule033::query()->where('immatriculation', '8888 TAB')->firstOrFail();
        $this->http($this->stock, $this->a)->post('/operations/garde/sorties', ['vehicule_id' => $v->id, 'agent_id' => $this->agent1->id, 'motif' => 'remorquage', 'objet' => 'Dépannage client'])
            ->assertRedirect(route('operations.garde.sorties'));
        $s = SortieVehicule033::query()->firstOrFail();
        $this->http($this->stock, $this->a)->post("/operations/garde/sorties/{$s->id}/terminer", ['km_retour' => 5])->assertSessionHasErrors('km_retour');
        $this->http($this->stock, $this->a)->post("/operations/garde/sorties/{$s->id}/terminer", ['km_retour' => 25])->assertRedirect(route('operations.garde.sorties'));
        self::assertSame(25, (int) Vehicule033::query()->findOrFail($v->id)->kilometrage);
    }
}
