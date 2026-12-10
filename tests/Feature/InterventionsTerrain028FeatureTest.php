<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\SuiviOperations;
use App\Models\Equipement028;
use App\Models\InterventionService;
use App\Services\InterventionsTerrain028;
use App\Services\MandatsService024;
use App\Services\ParcEquipements028;
use App\Services\StockMateriel021I;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class InterventionsTerrain028FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private InterventionsTerrain028 $terrain;
    private ParcEquipements028 $parc;
    private int $technicien;
    private int $detecteur;
    private int $batterie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('028');
        $this->terrain = app(InterventionsTerrain028::class);
        $this->parc = app(ParcEquipements028::class);
        $this->technicien = $this->membre('stock', $this->a)->id;
        $this->detecteur = $this->nouvelArticle($this->a, 'Détecteur de mouvement', true);
        $this->batterie = $this->nouvelArticle($this->a, 'Batterie 12 V', false);
        $this->entreeStock($this->a, $this->batterie, '10.00');
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function equipement(string $designation, ?string $serie = null, ?int $client = null): int
    {
        $this->connecter($this->direction, $this->a);
        return (int) $this->parc->creer($this->direction, ['client_id' => $client ?? $this->client, 'site_client_id' => $client === null ? $this->site : null, 'designation' => $designation,
            'categorie' => 'alarme', 'numero_serie' => $serie, 'date_installation' => now()->subDays(60)->toDateString()])->id;
    }

    private function cloture(array $sur = []): array
    {
        return $sur + ['date_realisation' => now()->subMinutes(30)->format('Y-m-d H:i'), 'compte_rendu' => 'Détecteur remplacé, test de bon fonctionnement effectué.',
            'resultat' => 'resolu', 'heure_arrivee' => now()->subHours(2)->format('Y-m-d H:i'), 'heure_depart' => now()->subHour()->format('Y-m-d H:i'),
            'signataire_client' => 'M. Rakoto', 'equipements' => [], 'materiel' => []];
    }

    private function mouvementsStock(): int
    {
        return DB::table('mouvements_stock')->where('societe_id', $this->a)->count();
    }

    private function etatInchange(int $interventionId, int $mouvements): void
    {
        self::assertSame('planifiee', $this->intervention($interventionId)->statut);
        self::assertSame($mouvements, $this->mouvementsStock());
        self::assertSame(0, DB::table('interventions_equipements_028')->count());
    }

    // ---------------------------------------------------------------- parcours complet

    public function test_cloture_detaillee_met_a_jour_intervention_parc_et_stock(): void
    {
        $e1 = $this->equipement('Sirène extérieure', 'SIR-1');
        $e2 = $this->equipement('Clavier', 'CLA-1');
        $this->entreeStock($this->a, $this->detecteur, '1.00', 'SN-A1');
        [$ticket, $intervention] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        $this->connecter($this->stock, $this->a);
        $ligne = $this->terrain->cloturer($this->stock, (int) $ticket->id, (int) $intervention->id, $this->cloture([
            'equipements' => [['equipement_id' => $e1, 'constat' => 'panne', 'note' => 'Batterie HS'], ['equipement_id' => $e2, 'constat' => 'ok', 'note' => '']],
            'materiel' => [['type' => 'consommation', 'article_id' => $this->batterie, 'quantite' => '2', 'numero_serie' => ''],
                ['type' => 'installation', 'article_id' => $this->detecteur, 'quantite' => '1', 'numero_serie' => 'SN-A1']]]));

        $i = $this->intervention((int) $ligne->id);
        self::assertSame(['terminee', 'resolu', 'M. Rakoto'], [$i->statut, $i->resultat, $i->signataire_client]);
        self::assertSame([now()->subHours(2)->format('Y-m-d H:i:00'), now()->subHour()->format('Y-m-d H:i:00')], [(string) $i->heure_arrivee, (string) $i->heure_depart]);
        self::assertStringContainsString('Détecteur remplacé', (string) $i->compte_rendu);

        self::assertSame('en_panne', Equipement028::query()->find($e1)->statut);
        self::assertSame('en_service', Equipement028::query()->find($e2)->statut);
        $evt = fn (int $id) => DB::table('evenements_equipement_028')->where('equipement_id', $id)->where('intervention_id', $i->id)->pluck('type')->all();
        self::assertSame(['panne'], $evt($e1));
        self::assertSame(['controle'], $evt($e2));
        self::assertSame(2, DB::table('interventions_equipements_028')->where('intervention_id', $i->id)->count());

        self::assertSame('8.00', $this->stockDe($this->batterie));
        $conso = DB::table('mouvements_stock')->where('reference_document', 'INT-'.$i->id)->where('type', 'sortie_sav')->first();
        self::assertSame([null, '2.00'], [$conso->client_id, $conso->quantite]);
        $pose = DB::table('mouvements_stock')->where('reference_document', 'INT-'.$i->id)->where('type', 'sortie_installation')->first();
        self::assertSame([$this->client, $this->site, 'SN-A1'], [(int) $pose->client_id, (int) $pose->site_client_id_021i, $pose->numero_serie]);
        $nouveau = Equipement028::query()->where('numero_serie', 'SN-A1')->firstOrFail();
        self::assertSame([$this->detecteur, $this->client, $this->site, 'en_service', (int) $pose->id, 'Détecteur de mouvement'],
            [(int) $nouveau->article_id, (int) $nouveau->client_id, (int) $nouveau->site_client_id, $nouveau->statut, (int) $nouveau->mouvement_id, $nouveau->designation]);
        self::assertSame(['installation'], $evt((int) $nouveau->id));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'interventions_services')->where('row_id', $i->id)->where('apres', 'like', '%cloture_detaillee%')->count());
        self::assertSame(['Sirène extérieure', 'Clavier'], array_map(static fn ($c) => $c->designation, $this->terrain->constatsDe((int) $i->id)));
        self::assertSame(['sortie_sav', 'sortie_installation'], array_map(static fn ($m) => $m->type, $this->terrain->materielDe((int) $i->id)));
    }

    public function test_remplacement_dun_equipement_retire_lancien_et_installe_le_nouveau(): void
    {
        $this->entreeStock($this->a, $this->detecteur, '1.00', 'D-OLD');
        $this->entreeStock($this->a, $this->detecteur, '1.00', 'D-NEW');
        app(StockMateriel021I::class)->mouvement($this->a, ['article_id' => $this->detecteur, 'type' => 'sortie_installation', 'quantite' => '1.00', 'date_mouvement' => now()->subDays(20)->toDateString(),
            'client_id' => $this->client, 'site_client_id_021i' => $this->site, 'numero_serie' => 'D-OLD', 'reference_document' => 'BL-OLD',
            'operation_uuid_021i' => InterventionsTerrain028::uuid('ancien')], $this->admin->id);
        $this->connecter($this->direction, $this->a);
        $this->parc->reprendreDepuisStock($this->direction);
        $ancien = (int) Equipement028::query()->where('numero_serie', 'D-OLD')->value('id');
        [$ticket, $intervention] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        $this->connecter($this->stock, $this->a);
        $this->terrain->cloturer($this->stock, (int) $ticket->id, (int) $intervention->id, $this->cloture([
            'equipements' => [['equipement_id' => $ancien, 'constat' => 'remplace', 'note' => 'Capteur défaillant']],
            'materiel' => [['type' => 'retrait', 'article_id' => $this->detecteur, 'quantite' => '1', 'numero_serie' => 'D-OLD'],
                ['type' => 'installation', 'article_id' => $this->detecteur, 'quantite' => '1', 'numero_serie' => 'D-NEW']]]));
        self::assertSame('retire', Equipement028::query()->find($ancien)->statut);
        self::assertSame(['installation', 'remplacement'], DB::table('evenements_equipement_028')->where('equipement_id', $ancien)->orderBy('id')->pluck('type')->all(), 'pas d’événement de retrait en double');
        $neuf = Equipement028::query()->where('numero_serie', 'D-NEW')->firstOrFail();
        self::assertSame(['en_service', $this->client], [$neuf->statut, (int) $neuf->client_id]);
        $installes = app(StockMateriel021I::class)->seriesInstallees($this->a, $this->client)->pluck('numero_serie')->all();
        self::assertSame(['D-NEW'], $installes, 'le stock confirme : l’ancien est revenu au dépôt, le nouveau est chez le client');
        self::assertSame(1, Equipement028::query()->where('numero_serie', 'D-OLD')->count());
    }

    // ---------------------------------------------------------------- tout ou rien

    public function test_une_erreur_de_stock_annule_toute_la_cloture(): void
    {
        $e1 = $this->equipement('Sirène', 'SIR-9');
        [$ticket, $intervention] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        $avant = $this->mouvementsStock();
        $this->connecter($this->stock, $this->a);
        try {
            $this->terrain->cloturer($this->stock, (int) $ticket->id, (int) $intervention->id, $this->cloture([
                'equipements' => [['equipement_id' => $e1, 'constat' => 'panne', 'note' => 'HS']],
                'materiel' => [['type' => 'consommation', 'article_id' => $this->batterie, 'quantite' => '1'], ['type' => 'consommation', 'article_id' => $this->batterie, 'quantite' => '999']]]));
            self::fail('Refus attendu : stock insuffisant');
        } catch (\Illuminate\Validation\ValidationException $e) {
            self::assertNotEmpty(array_filter(array_keys($e->errors()), static fn ($k) => str_starts_with($k, 'materiel.1.')), 'erreur rattachée à la ligne fautive : '.json_encode(array_keys($e->errors())));
        }
        $this->etatInchange((int) $intervention->id, $avant);
        self::assertSame('10.00', $this->stockDe($this->batterie));
        self::assertSame('en_service', Equipement028::query()->find($e1)->statut);
        self::assertSame(['installation'], DB::table('evenements_equipement_028')->where('equipement_id', $e1)->pluck('type')->all());
        self::assertNull($this->intervention((int) $intervention->id)->heure_arrivee);
    }

    public function test_validations_sans_aucun_effet(): void
    {
        $e1 = $this->equipement('Sirène', 'SIR-2');
        $autreClient = $this->nouveauClient($this->a, 'Autre client');
        $eAutre = $this->equipement('Caméra d’un autre client', 'CAM-X', $autreClient);
        $articleB = $this->nouvelArticle($this->b, 'Article de B');
        [$ticket, $intervention] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        $avant = $this->mouvementsStock();
        $this->connecter($this->stock, $this->a);
        $c = fn (array $sur) => fn () => $this->terrain->cloturer($this->stock, (int) $ticket->id, (int) $intervention->id, $this->cloture($sur));
        $this->refus($c(['date_realisation' => now()->addHour()->format('Y-m-d H:i')]), 'date_realisation', 'date future');
        $this->refus($c(['date_realisation' => 'hier']), 'date_realisation', 'date invalide');
        $this->refus($c(['compte_rendu' => 'ok']), 'compte_rendu', 'compte rendu court');
        $this->refus($c(['resultat' => 'termine']), 'resultat', 'résultat inconnu');
        $this->refus($c(['heure_arrivee' => now()->subHour()->format('Y-m-d H:i'), 'heure_depart' => now()->subHours(2)->format('Y-m-d H:i')]), 'heure_depart', 'départ avant arrivée');
        $this->refus($c(['heure_depart' => now()->addHours(2)->format('Y-m-d H:i')]), 'heure_depart', 'départ futur');
        $this->refus($c(['signataire_client' => str_repeat('x', 151)]), 'signataire_client', 'signataire trop long');
        $this->refus($c(['equipements' => [['equipement_id' => $eAutre, 'constat' => 'panne']]]), 'equipements.0.equipement_id', 'équipement d’un autre client');
        $this->refus($c(['equipements' => [['equipement_id' => $e1, 'constat' => 'panne'], ['equipement_id' => $e1, 'constat' => 'ok']]]), 'equipements.1.equipement_id', 'deux constats pour un équipement');
        $this->refus($c(['equipements' => [['equipement_id' => $e1, 'constat' => 'magie']]]), 'equipements.0.constat', 'constat inconnu');
        $this->refus($c(['materiel' => [['type' => 'magie', 'article_id' => $this->batterie, 'quantite' => '1']]]), 'materiel.0.type', 'type de matériel');
        $this->refus($c(['materiel' => [['type' => 'consommation', 'article_id' => $articleB, 'quantite' => '1']]]), 'materiel.0.article_id', 'article d’une autre société');
        $this->refus($c(['materiel' => [['type' => 'consommation', 'article_id' => $this->batterie, 'quantite' => '0']]]), 'materiel.0.quantite', 'quantité nulle');
        $this->refus($c(['materiel' => [['type' => 'consommation', 'article_id' => $this->batterie, 'quantite' => '1.234']]]), 'materiel.0.quantite', 'trois décimales');
        $this->refus($c(['materiel' => [['type' => 'installation', 'article_id' => $this->detecteur, 'quantite' => '1', 'numero_serie' => '']]]), 'materiel.0.numero_serie', 'série obligatoire pour un article suivi');
        $this->etatInchange((int) $intervention->id, $avant);

        $this->terrain->cloturer($this->stock, (int) $ticket->id, (int) $intervention->id, $this->cloture());
        $this->refus($c([]), 'intervention', 'seconde clôture');
        self::assertSame($avant, $this->mouvementsStock());
    }

    public function test_rejouer_la_meme_cloture_ne_duplique_aucun_mouvement(): void
    {
        [$ticket, $intervention] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        $this->connecter($this->stock, $this->a);
        // Une pièce consommée n'a pas de numéro de série : seul l'identifiant d'opération peut empêcher un doublon.
        $donnees = $this->cloture(['materiel' => [['type' => 'consommation', 'article_id' => $this->batterie, 'quantite' => '1']]]);
        $this->terrain->cloturer($this->stock, (int) $ticket->id, (int) $intervention->id, $donnees);
        $mouvements = $this->mouvementsStock();
        self::assertSame('9.00', $this->stockDe($this->batterie));
        // Double envoi concurrent : la seconde requête a passé les contrôles avant la première validation ; on rétablit l'état « planifiée ».
        DB::table('interventions_services')->where('id', $intervention->id)->update(['statut' => 'planifiee', 'resultat' => null, 'date_realisation' => null, 'compte_rendu' => null]);
        try {
            $this->terrain->cloturer($this->stock, (int) $ticket->id, (int) $intervention->id, $donnees);
            self::fail('Refus attendu : mouvement déjà enregistré');
        } catch (\Illuminate\Validation\ValidationException $e) {
            self::assertArrayHasKey('materiel.0.operation_uuid_021i', $e->errors());
        }
        self::assertSame($mouvements, $this->mouvementsStock());
        self::assertSame('9.00', $this->stockDe($this->batterie), 'la batterie n’est consommée qu’une fois');
        self::assertSame('planifiee', $this->intervention((int) $intervention->id)->statut, 'la seconde tentative est entièrement annulée');
    }

    public function test_ticket_ou_intervention_dune_autre_societe_ou_dun_autre_ticket(): void
    {
        [$ticket, $intervention] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        [$autreTicket] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        $this->connecter($this->directionB, $this->b);
        foreach ([[$ticket->id, $intervention->id], [$autreTicket->id, $intervention->id]] as $k => [$t, $i]) {
            try {
                $this->connecter($k === 0 ? $this->directionB : $this->direction, $k === 0 ? $this->b : $this->a);
                $this->terrain->cloturer($k === 0 ? $this->directionB : $this->direction, (int) $t, (int) $i, $this->cloture());
                self::fail('404 attendu');
            } catch (ModelNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('planifiee', $this->intervention((int) $intervention->id)->statut);
    }

    // ---------------------------------------------------------------- droits

    public function test_droits_et_prestataire_sans_droits_de_stock(): void
    {
        $e1 = $this->equipement('Sirène', 'SIR-3');
        [$ticket, $intervention] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->terrain->cloturer($interdit, (int) $ticket->id, (int) $intervention->id, $this->cloture());
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        self::assertFalse(InterventionsTerrain028::peutSaisirMateriel($intervenant, $this->a));
        self::assertTrue(InterventionsTerrain028::peutSaisirMateriel($this->stock, $this->a));
        self::assertTrue(InterventionsTerrain028::peutSaisirMateriel($this->direction, $this->a));
        $avant = $this->mouvementsStock();
        $this->connecter($intervenant, $this->a);
        try {
            $this->terrain->cloturer($intervenant, (int) $ticket->id, (int) $intervention->id, $this->cloture(['materiel' => [['type' => 'consommation', 'article_id' => $this->batterie, 'quantite' => '1']]]));
            self::fail('403 attendu : pas de droits de stock');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        $this->etatInchange((int) $intervention->id, $avant);
        $this->terrain->cloturer($intervenant, (int) $ticket->id, (int) $intervention->id, $this->cloture(['equipements' => [['equipement_id' => $e1, 'constat' => 'repare', 'note' => 'Reconnecté']]]));
        self::assertSame('terminee', $this->intervention((int) $intervention->id)->statut);
        self::assertSame($avant, $this->mouvementsStock(), 'le prestataire clôture sans toucher au stock');
        self::assertSame(1, DB::table('interventions_equipements_028')->where('equipement_id', $e1)->count());
    }

    public function test_la_cloture_simple_reste_sans_effet_sur_le_parc_et_le_stock(): void
    {
        $e1 = $this->equipement('Sirène', 'SIR-4');
        [$ticket, $intervention] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        $avant = $this->mouvementsStock();
        $this->connecter($this->direction, $this->a);
        app(SuiviOperations::class)->terminerIntervention($ticket, $intervention, ['date_realisation' => now()->format('Y-m-d H:i:s'), 'compte_rendu' => 'Passage rapide', 'resultat' => 'resolu']);
        self::assertSame($avant, $this->mouvementsStock());
        self::assertSame(0, DB::table('interventions_equipements_028')->count());
        self::assertSame(['installation'], DB::table('evenements_equipement_028')->where('equipement_id', $e1)->pluck('type')->all());
        self::assertSame(60, (int) $this->intervention((int) $intervention->id)->duree_prevue_min);
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_de_la_cloture_detaillee(): void
    {
        $e1 = $this->equipement('<script>alert(1)</script>', 'SIR-5');
        [$ticket, $intervention] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        $url = '/operations/tickets/'.$ticket->id.'/interventions/'.$intervention->id.'/cloture';
        $this->http($this->direction, $this->a)->get('/operations/tickets/'.$ticket->id)->assertOk()->assertSee('Clôture détaillée');
        $page = $this->http($this->direction, $this->a)->get($url)->assertOk();
        $page->assertSee('Ajouter une ligne de matériel')->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $corps = ['date_realisation' => now()->subMinutes(10)->format('Y-m-d\TH:i'), 'compte_rendu' => 'Sirène remise en service.', 'resultat' => 'resolu',
            'equipements' => [['equipement_id' => $e1, 'constat' => 'repare', 'note' => 'Câble reconnecté']], 'materiel' => [['type' => 'consommation', 'article_id' => $this->batterie, 'quantite' => '1']]];
        $this->http($this->direction, $this->a)->post($url, ['compte_rendu' => 'x'] + $corps)->assertSessionHasErrors('compte_rendu');
        $this->http($this->direction, $this->a)->post($url, ['materiel' => [['type' => 'consommation', 'article_id' => $this->batterie, 'quantite' => '999']]] + $corps)->assertSessionHasErrors('materiel.0.quantite');
        self::assertSame('planifiee', $this->intervention((int) $intervention->id)->statut);
        $this->http($this->direction, $this->a)->post($url, $corps)->assertRedirect('/operations/tickets/'.$ticket->id);
        self::assertSame('terminee', $this->intervention((int) $intervention->id)->statut);
        self::assertSame('9.00', $this->stockDe($this->batterie));
        $this->http($this->direction, $this->a)->get($url)->assertRedirect('/operations/tickets/'.$ticket->id);
        $this->http($this->direction, $this->a)->get('/operations/tickets/'.$ticket->id)->assertOk()->assertSee('Sirène remise en service.');
        $this->http($this->direction, $this->a)->get('/operations/parc/'.$e1)->assertOk()->assertSee('Réparé / remis en service')->assertSee('intervention n°'.$intervention->id);
    }

    public function test_pages_http_droits_et_isolation(): void
    {
        [$ticket, $intervention] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        $url = '/operations/tickets/'.$ticket->id.'/interventions/'.$intervention->id.'/cloture';
        $corps = ['date_realisation' => now()->subMinutes(10)->format('Y-m-d\TH:i'), 'compte_rendu' => 'Passage effectué.', 'resultat' => 'resolu'];
        $this->http($this->comptable, $this->a)->get($url)->assertForbidden();
        $this->http($this->comptable, $this->a)->post($url, $corps)->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post($url, $corps)->assertForbidden();
        $this->http($this->directionB, $this->b)->get($url)->assertNotFound();
        $this->http($this->directionB, $this->b)->post($url, $corps)->assertNotFound();
        $intervenant = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $this->http($intervenant, $this->a)->get($url)->assertOk()->assertDontSee('Ajouter une ligne de matériel')->assertSee('droits de stock');
        $this->http($intervenant, $this->a)->post($url, $corps + ['materiel' => [['type' => 'consommation', 'article_id' => $this->batterie, 'quantite' => '1']]])->assertForbidden();
        self::assertSame('planifiee', $this->intervention((int) $intervention->id)->statut);
        $this->http($intervenant, $this->a)->post($url, $corps)->assertRedirect('/operations/tickets/'.$ticket->id);
        self::assertSame('terminee', $this->intervention((int) $intervention->id)->statut);
        // L'intervention d'un autre ticket ne se clôture pas par une URL détournée.
        [$autre, $autreIntervention] = $this->ticketAvecIntervention($this->direction, $this->a, $this->technicien);
        $this->http($this->direction, $this->a)->get('/operations/tickets/'.$ticket->id.'/interventions/'.$autreIntervention->id.'/cloture')->assertNotFound();
    }
}
