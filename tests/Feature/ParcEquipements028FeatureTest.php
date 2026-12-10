<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Equipement028;
use App\Services\MandatsService024;
use App\Services\ParcEquipements028;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class ParcEquipements028FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private ParcEquipements028 $parc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('028');
        $this->parc = app(ParcEquipements028::class);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function donnees(array $sur = []): array
    {
        return $sur + ['client_id' => $this->client, 'site_client_id' => $this->site, 'designation' => 'Centrale d’alarme', 'categorie' => 'alarme',
            'marque_modele' => 'Ajax Hub 2', 'numero_serie' => 'SN-'.bin2hex(random_bytes(4)), 'emplacement' => 'Local technique',
            'date_installation' => now()->subDays(40)->toDateString(), 'garantie_jusqu_au' => now()->addYear()->toDateString()];
    }

    private function evenements(int $id): array
    {
        return DB::table('evenements_equipement_028')->where('equipement_id', $id)->orderBy('id')->pluck('type')->all();
    }

    public function test_creation_historique_et_audit(): void
    {
        $this->connecter($this->direction, $this->a);
        $e = $this->parc->creer($this->direction, $this->donnees(['numero_serie' => 'SN-001']));
        self::assertSame(['en_service', 'Centrale d’alarme', 'SN-001', $this->a], [$e->statut, $e->designation, $e->numero_serie, (int) $e->societe_id]);
        self::assertSame(['installation'], $this->evenements((int) $e->id));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'equipements_028')->where('row_id', $e->id)->where('action', 'create')->count());
        $article = $this->nouvelArticle($this->a, 'Détecteur de mouvement');
        $deux = $this->parc->creer($this->direction, $this->donnees(['designation' => '', 'article_id' => $article, 'numero_serie' => null]));
        self::assertSame('Détecteur de mouvement', $deux->designation, 'désignation reprise de l’article');
    }

    public function test_validations_de_la_fiche(): void
    {
        $this->connecter($this->direction, $this->a);
        $clientB = $this->nouveauClient($this->b);
        $siteB = $this->nouveauSite($this->b, $clientB);
        $autreClient = $this->nouveauClient($this->a, 'Autre client');
        $siteAutre = $this->nouveauSite($this->a, $autreClient);
        $contratAutre = $this->nouveauContrat($this->a, $autreClient);
        $articleB = $this->nouvelArticle($this->b, 'Article de B');
        $f = fn (array $sur) => fn () => $this->parc->creer($this->direction, $this->donnees($sur));
        $this->refus($f(['client_id' => $clientB]), 'client_id', 'client d’une autre société');
        $this->refus($f(['client_id' => null]), 'client_id', 'client manquant');
        $this->refus($f(['site_client_id' => $siteAutre]), 'site_client_id', 'site d’un autre client');
        $this->refus($f(['site_client_id' => $siteB]), 'site_client_id', 'site d’une autre société');
        $this->refus($f(['contrat_id' => $contratAutre]), 'contrat_id', 'contrat d’un autre client');
        $this->refus($f(['article_id' => $articleB]), 'article_id', 'article d’une autre société');
        $this->refus($f(['designation' => '']), 'designation', 'désignation vide sans article');
        $this->refus($f(['categorie' => 'magie']), 'categorie', 'catégorie inconnue');
        $this->refus($f(['date_installation' => now()->addDay()->toDateString()]), 'date_installation', 'date future');
        $this->refus($f(['date_installation' => '2026-02-31']), 'date_installation', 'date invalide');
        $this->refus($f(['garantie_jusqu_au' => now()->subYear()->toDateString()]), 'garantie_jusqu_au', 'garantie avant l’installation');
        $this->refus($f(['numero_serie' => str_repeat('9', 81)]), 'numero_serie', 'série trop longue');
        self::assertSame(0, Equipement028::query()->count());

        $this->parc->creer($this->direction, $this->donnees(['numero_serie' => 'DOUBLON']));
        $this->refus($f(['numero_serie' => 'DOUBLON']), 'numero_serie', 'série en double (hors catalogue)');
        $article = $this->nouvelArticle($this->a, 'Détecteur');
        $this->parc->creer($this->direction, $this->donnees(['numero_serie' => 'DOUBLON', 'article_id' => $article]));
        $this->refus($f(['numero_serie' => 'DOUBLON', 'article_id' => $article]), 'numero_serie', 'série en double pour un même article');
        self::assertSame(2, Equipement028::query()->count(), 'la même série pour deux articles différents est admise');
    }

    public function test_modification_client_immuable_et_historique_des_changements(): void
    {
        $this->connecter($this->direction, $this->a);
        $e = $this->parc->creer($this->direction, $this->donnees());
        $autre = $this->nouveauClient($this->a, 'Autre client');
        $this->refus(fn () => $this->parc->modifier($this->direction, (int) $e->id, $this->donnees(['client_id' => $autre])), 'client_id', 'changement de client');
        $this->parc->modifier($this->direction, (int) $e->id, $this->donnees(['numero_serie' => $e->numero_serie, 'emplacement' => 'Entrée principale', 'marque_modele' => $e->marque_modele,
            'date_installation' => (string) $e->date_installation, 'garantie_jusqu_au' => (string) $e->garantie_jusqu_au]));
        $e->refresh();
        self::assertSame('Entrée principale', $e->emplacement);
        self::assertSame(['installation', 'modification'], $this->evenements((int) $e->id));
        $description = DB::table('evenements_equipement_028')->where('equipement_id', $e->id)->where('type', 'modification')->value('description');
        self::assertStringContainsString('emplacement', (string) $description);
        $avant = count($this->evenements((int) $e->id));
        $this->parc->modifier($this->direction, (int) $e->id, $this->donnees(['numero_serie' => $e->numero_serie, 'emplacement' => 'Entrée principale', 'marque_modele' => $e->marque_modele,
            'date_installation' => (string) $e->date_installation, 'garantie_jusqu_au' => (string) $e->garantie_jusqu_au]));
        self::assertCount($avant, $this->evenements((int) $e->id), 'aucune modification : aucun événement');
    }

    public function test_etats_notes_obligatoires_et_reinstallation(): void
    {
        $this->connecter($this->direction, $this->a);
        $e = $this->parc->creer($this->direction, $this->donnees(['numero_serie' => 'SN-ETAT']));
        $id = (int) $e->id;
        $this->refus(fn () => $this->parc->changerStatut($this->direction, $id, 'en_panne', ''), 'note', 'panne sans note');
        $this->refus(fn () => $this->parc->changerStatut($this->direction, $id, 'inconnu', 'x'), 'statut', 'statut inconnu');
        $this->refus(fn () => $this->parc->changerStatut($this->direction, $id, 'en_service', ''), 'statut', 'déjà en service');
        $this->parc->changerStatut($this->direction, $id, 'en_panne', 'Ne communique plus');
        $this->parc->changerStatut($this->direction, $id, 'en_service', '');
        $this->parc->changerStatut($this->direction, $id, 'retire', 'Remplacé par un modèle plus récent');
        self::assertSame(['installation', 'panne', 'reparation', 'retrait'], $this->evenements($id));
        $this->refus(fn () => $this->parc->changerStatut($this->direction, $id, 'en_service', ''), 'statut', 'un équipement retiré ne change plus d’état');

        $f = fn (array $sur) => fn () => $this->parc->creer($this->direction, $this->donnees(['numero_serie' => 'SN-ETAT'] + $sur));
        $this->refus($f([]), 'numero_serie', 'série d’un équipement retiré');
        $this->refus(fn () => $this->parc->reinstaller($this->direction, (int) $this->parc->creer($this->direction, $this->donnees())->id, ['date_installation' => now()->toDateString()]), 'statut', 'réinstaller un équipement en service');

        $autreClient = $this->nouveauClient($this->a, 'Autre client');
        $autreSite = $this->nouveauSite($this->a, $autreClient, 'Dépôt');
        $this->refus(fn () => $this->parc->reinstaller($this->direction, $id, ['client_id' => $autreClient, 'site_client_id' => $this->site, 'date_installation' => now()->toDateString()]), 'site_client_id', 'site d’un autre client');
        $this->parc->reinstaller($this->direction, $id, ['client_id' => $autreClient, 'site_client_id' => $autreSite, 'emplacement' => 'Accueil', 'date_installation' => now()->toDateString()]);
        $e->refresh();
        self::assertSame(['en_service', $autreClient, $autreSite, 'Accueil'], [$e->statut, (int) $e->client_id, (int) $e->site_client_id, $e->emplacement]);
        self::assertSame('reinstallation', last($this->evenements($id)));
        self::assertSame(1, Equipement028::query()->where('numero_serie', 'SN-ETAT')->count(), 'même fiche, pas de doublon');
    }

    public function test_reprise_du_parc_depuis_le_stock_sans_rien_ecrire_dans_le_stock(): void
    {
        $detecteur = $this->nouvelArticle($this->a, 'Détecteur de fumée', true);
        $batterie = $this->nouvelArticle($this->a, 'Batterie', false);
        foreach (['D-1', 'D-2', 'D-3'] as $s) {
            $this->entreeStock($this->a, $detecteur, '1.00', $s);
        }
        $this->entreeStock($this->a, $batterie, '10.00');
        $stock = app(\App\Services\StockMateriel021I::class);
        foreach (['D-1', 'D-2'] as $i => $s) {
            $stock->mouvement($this->a, ['article_id' => $detecteur, 'type' => 'sortie_installation', 'quantite' => '1.00', 'date_mouvement' => now()->subDays(10 - $i)->toDateString(),
                'client_id' => $this->client, 'site_client_id_021i' => $this->site, 'numero_serie' => $s, 'reference_document' => 'BL-1',
                'operation_uuid_021i' => \App\Services\InterventionsTerrain028::uuid('inst-'.$s)], $this->admin->id);
        }
        $stock->mouvement($this->a, ['article_id' => $batterie, 'type' => 'sortie_installation', 'quantite' => '4.00', 'date_mouvement' => now()->subDays(9)->toDateString(),
            'client_id' => $this->client, 'site_client_id_021i' => $this->site, 'reference_document' => 'BL-2', 'operation_uuid_021i' => \App\Services\InterventionsTerrain028::uuid('inst-bat')], $this->admin->id);
        $mouvements = DB::table('mouvements_stock')->where('societe_id', $this->a)->count();

        $this->connecter($this->direction, $this->a);
        self::assertSame(['crees' => 2, 'existants' => 0], $this->parc->reprendreDepuisStock($this->direction));
        $eqs = Equipement028::query()->orderBy('numero_serie')->get();
        self::assertSame(['D-1', 'D-2'], $eqs->pluck('numero_serie')->all(), 'seules les unités à numéro de série sont reprises');
        self::assertSame(['Détecteur de fumée', $this->client, $this->site, 'en_service', now()->subDays(10)->toDateString()],
            [$eqs[0]->designation, (int) $eqs[0]->client_id, (int) $eqs[0]->site_client_id, $eqs[0]->statut, (string) $eqs[0]->date_installation]);
        self::assertNotNull($eqs[0]->mouvement_id);
        self::assertSame($mouvements, DB::table('mouvements_stock')->where('societe_id', $this->a)->count(), 'aucune écriture de stock');
        self::assertSame(['crees' => 0, 'existants' => 2], $this->parc->reprendreDepuisStock($this->direction), 'idempotent');
        $this->parc->changerStatut($this->direction, (int) $eqs[0]->id, 'retire', 'Dépose volontaire');
        self::assertSame(['crees' => 0, 'existants' => 2], $this->parc->reprendreDepuisStock($this->direction), 'un équipement retiré n’est pas recréé');
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->parc->reprendreDepuisStock($interdit);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_liste_filtres_indicateurs_et_isolation(): void
    {
        $this->connecter($this->direction, $this->a);
        $ok = $this->parc->creer($this->direction, $this->donnees(['designation' => 'Caméra dôme', 'categorie' => 'video', 'numero_serie' => 'CAM-1', 'emplacement' => 'Parking', 'garantie_jusqu_au' => now()->addDays(30)->toDateString()]));
        $this->parc->creer($this->direction, $this->donnees(['designation' => 'Sirène', 'numero_serie' => 'SIR-1', 'garantie_jusqu_au' => now()->addYear()->toDateString()]));
        $this->parc->creer($this->direction, $this->donnees(['designation' => 'Clavier', 'numero_serie' => 'CLA-1', 'garantie_jusqu_au' => now()->subDays(5)->toDateString(), 'date_installation' => now()->subYear()->toDateString()]));
        $this->parc->creer($this->direction, $this->donnees(['designation' => 'Sans garantie', 'numero_serie' => null, 'garantie_jusqu_au' => null]));
        $this->parc->changerStatut($this->direction, (int) $ok->id, 'en_panne', 'Image brouillée');
        $noms = fn (array $f) => $this->parc->liste($f)->pluck('designation')->all();
        self::assertSame(['Caméra dôme'], $noms(['categorie' => 'video']));
        self::assertSame(['Caméra dôme'], $noms(['statut' => 'en_panne']));
        self::assertSame(['Caméra dôme'], $noms(['garantie' => 'bientot']));
        self::assertSame(['Clavier'], $noms(['garantie' => 'expiree']));
        self::assertSame(['Caméra dôme', 'Sirène'], $noms(['garantie' => 'sous']));
        self::assertSame(['Caméra dôme'], $noms(['q' => 'parking']));
        self::assertSame(['Sirène'], $noms(['q' => 'SIR-']));
        self::assertSame([], $noms(['q' => '%']), 'les jokers de recherche sont neutralisés');
        self::assertSame(['en_service' => 3, 'en_panne' => 1, 'retires' => 0, 'garantie_proche' => 1], $this->parc->indicateurs());

        $this->connecter($this->directionB, $this->b);
        self::assertSame([], $noms([]));
        self::assertSame(['en_service' => 0, 'en_panne' => 0, 'retires' => 0, 'garantie_proche' => 0], $this->parc->indicateurs());
        try {
            $this->parc->changerStatut($this->directionB, (int) $ok->id, 'retire', 'Tentative inter-société');
            self::fail('404 attendu');
        } catch (ModelNotFoundException) {
            self::addToAssertionCount(1);
        }
    }

    public function test_seuls_les_roles_dexploitation_ecrivent_et_le_prestataire_intervenant_aussi(): void
    {
        $e = null;
        $this->connecter($this->stock, $this->a);
        $e = $this->parc->creer($this->stock, $this->donnees());
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->parc->creer($interdit, $this->donnees());
                self::fail('403 attendu');
            } catch (HttpException $x) {
                self::assertSame(403, $x->getStatusCode());
            }
        }
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $this->connecter($intervenant, $this->a);
        self::assertSame('en_panne', (function () use ($intervenant, $e) {
            $this->parc->changerStatut($intervenant, (int) $e->id, 'en_panne', 'Constat du prestataire');
            return $e->fresh()->statut;
        })());
    }

    public function test_contraintes_sql_du_parc(): void
    {
        $this->connecter($this->direction, $this->a);
        $article = $this->nouvelArticle($this->a, 'Détecteur');
        $base = ['societe_id' => $this->a, 'client_id' => $this->client, 'article_id' => $article, 'designation' => 'x', 'numero_serie' => 'U-1',
            'date_installation' => '2026-01-10', 'created_at' => now(), 'updated_at' => now()];
        DB::table('equipements_028')->insert($base);
        foreach (['série en double pour un article' => $base, 'garantie avant l’installation' => array_merge($base, ['numero_serie' => 'U-2', 'garantie_jusqu_au' => '2026-01-01']),
            'catégorie hors liste' => array_merge($base, ['numero_serie' => 'U-3', 'categorie' => 'magie'])] as $cas => $ligne) {
            try {
                DB::table('equipements_028')->insert($ligne);
                self::fail('Contrainte attendue : '.$cas);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_parcours_http_du_parc(): void
    {
        $this->http($this->direction, $this->a)->get('/operations/parc')->assertOk()->assertSee('Parc d’équipements');
        $this->http($this->direction, $this->a)->get('/operations/parc/nouveau?client='.$this->client)->assertOk()->assertSee('Nouvel équipement');
        $corps = ['client_id' => $this->client, 'site_client_id' => $this->site, 'designation' => '<script>alert(1)</script>', 'categorie' => 'alarme',
            'numero_serie' => 'HTTP-1', 'date_installation' => now()->subDays(3)->toDateString(), 'garantie_jusqu_au' => now()->addYear()->toDateString()];
        $this->http($this->direction, $this->a)->post('/operations/parc', ['date_installation' => now()->addDay()->toDateString()] + $corps)->assertSessionHasErrors('date_installation');
        $this->http($this->direction, $this->a)->post('/operations/parc', ['categorie' => 'magie'] + $corps)->assertSessionHasErrors('categorie');
        self::assertSame(0, Equipement028::query()->count());
        $this->http($this->direction, $this->a)->post('/operations/parc', $corps)->assertRedirect();
        $e = Equipement028::query()->firstOrFail();
        $fiche = $this->http($this->direction, $this->a)->get('/operations/parc/'.$e->id)->assertOk();
        $fiche->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)->assertSee('Installation enregistrée');
        $this->http($this->direction, $this->a)->get('/operations/parc')->assertOk()->assertSee('HTTP-1')->assertDontSee('<script>alert(1)</script>', false);
        $this->http($this->direction, $this->a)->get('/operations/parc/'.$e->id.'/modifier')->assertOk();
        $this->http($this->direction, $this->a)->put('/operations/parc/'.$e->id, ['designation' => 'Centrale', 'emplacement' => 'Hall'] + $corps)->assertRedirect('/operations/parc/'.$e->id);
        self::assertSame(['Centrale', 'Hall'], [$e->fresh()->designation, $e->fresh()->emplacement]);
        $this->http($this->direction, $this->a)->post('/operations/parc/'.$e->id.'/statut', ['statut' => 'en_panne'])->assertRedirect()->assertSessionHasErrors('note');
        $this->http($this->direction, $this->a)->post('/operations/parc/'.$e->id.'/statut', ['statut' => 'en_panne', 'note' => 'Plus de communication'])->assertRedirect('/operations/parc/'.$e->id);
        $this->http($this->direction, $this->a)->get('/operations/parc?statut=en_panne')->assertOk()->assertSee('HTTP-1');
        $this->http($this->direction, $this->a)->post('/operations/parc/'.$e->id.'/statut', ['statut' => 'retire', 'note' => 'Déposé'])->assertRedirect();
        $this->http($this->direction, $this->a)->get('/operations/parc/'.$e->id)->assertOk()->assertSee('Réinstaller');
        $this->http($this->direction, $this->a)->post('/operations/parc/'.$e->id.'/reinstaller', ['date_installation' => now()->toDateString()])->assertRedirect('/operations/parc/'.$e->id);
        self::assertSame('en_service', $e->fresh()->statut);
        // Droits et isolation.
        $this->http($this->comptable, $this->a)->get('/operations/parc')->assertOk();
        $this->http($this->comptable, $this->a)->post('/operations/parc', $corps)->assertForbidden();
        $this->http($this->comptable, $this->a)->post('/operations/parc/'.$e->id.'/statut', ['statut' => 'en_panne', 'note' => 'Sans droit'])->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post('/operations/parc/reprise-stock')->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/operations/parc/'.$e->id)->assertNotFound();
        $this->http($this->directionB, $this->b)->post('/operations/parc/'.$e->id.'/statut', ['statut' => 'retire', 'note' => 'Autre société'])->assertNotFound();
        $this->http($this->direction, $this->a)->post('/operations/parc/reprise-stock')->assertRedirect('/operations/parc');
    }
}
