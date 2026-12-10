<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Models\Client;
use App\Models\ContratClient;
use App\Models\DevisCommercial025;
use App\Models\Facture;
use App\Services\FacturationDevis026;
use App\Services\MandatsService024;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesCommercial026;
use Tests\TestCase;

final class FacturationDevis026FeatureTest extends TestCase
{
    use FixturesCommercial026;

    private FacturationDevis026 $fact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('026');
        $this->fact = app(FacturationDevis026::class);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function saisie(array $sur = []): array
    {
        return $sur + ['numero' => 'FA-26-0001', 'date_facture' => now()->toDateString(), 'delai_jours' => 30];
    }

    private function devisMixte(?int $client = null): DevisCommercial025
    {
        $client ??= $this->client($this->a, 'C'.bin2hex(random_bytes(5)), 'Hôtel Soleil');
        return $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), $this->lignesMixtes());
    }

    // ---------------------------------------------------------------- facturation

    public function test_la_facture_reprend_exactement_les_lignes_ponctuelles_du_devis(): void
    {
        $client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
        $d = $this->devisMixte($client);
        $ponctuel = $this->fact->ponctuel((int) $d->id);
        self::assertSame(['230000.00', '36000.00'], [$ponctuel['ht'], $ponctuel['tva']]);
        self::assertSame(1, $this->fact->requete('a_facturer')->count());

        $this->connecter($this->comptable, $this->a);
        $facture = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
        $f = Facture::query()->findOrFail($facture->id);
        self::assertSame(['FA-26-0001', now()->toDateString(), $client, '230000.00', '36000.00', 30, 'facture'],
            [$f->numero, $f->date_facture, (int) $f->client_id, $f->montant_ht, $f->tva, (int) $f->delai_jours, $f->origine]);
        self::assertStringStartsWith('Facture — devis '.$d->numero, (string) $f->type_service);
        foreach (['Installation', 'Câblage', 'BC-26', $d->numero] as $attendu) {
            self::assertStringContainsString($attendu, (string) $f->observations);
        }
        self::assertStringNotContainsString('Télésurveillance', (string) $f->observations, 'les lignes récurrentes ne sont pas facturées');

        $lien = DB::table('facturations_devis_026')->where('devis_id', $d->id)->first();
        self::assertSame([(int) $f->id, '230000.00', '36000.00', $this->a], [(int) $lien->facture_id, $lien->montant_ht, $lien->montant_tva, (int) $lien->societe_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'facturations_devis_026')->where('row_id', $d->id)->where('action', 'create')->count());
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'factures')->where('row_id', $f->id)->where('action', 'create')->count(), 'journal comptable habituel');
        self::assertSame(0, $this->fact->requete('a_facturer')->count());
        self::assertSame(1, $this->fact->requete('facture')->count());
        self::assertSame('FA-26-0001', $this->fact->factureDe((int) $d->id)->numero);
        self::assertSame($this->a, (int) $f->societe_id);
    }

    public function test_refus_de_facturation_dans_les_cas_incoherents(): void
    {
        $client = $this->client($this->a);
        $d = $this->devisMixte($client);
        $this->connecter($this->comptable, $this->a);
        $f = fn (array $sur, ?int $id = null) => fn () => $this->fact->facturer($this->comptable, $id ?? (int) $d->id, $this->saisie($sur));

        $this->refus($f(['numero' => '']), 'numero', 'numéro vide');
        $this->refus($f(['numero' => str_repeat('X', 51)]), 'numero', 'numéro trop long');
        $this->refus($f(['date_facture' => '2026-02-31']), 'date_facture', 'date invalide');
        $this->refus($f(['date_facture' => now()->addDay()->toDateString()]), 'date_facture', 'date future');
        $this->refus($f(['date_facture' => now()->subDay()->toDateString()]), 'date_facture', 'avant l’acceptation');
        $this->refus($f(['delai_jours' => 4000]), 'delai_jours', 'délai hors bornes');
        self::assertSame(0, Facture::query()->count(), 'aucune facture après les refus');

        $this->connecter($this->commercial, $this->a);
        $envoye = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $client]), $this->lignesMixtes());
        $this->connecter($this->comptable, $this->a);
        $this->refus($f([], (int) $envoye->id), 'devis', 'devis non accepté');

        $recurrent = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), [$this->ligne('Abonnement', 'mensuel', '1', '10000.00')]);
        $this->connecter($this->comptable, $this->a);
        $this->refus($f([], (int) $recurrent->id), 'devis', 'aucune ligne ponctuelle');
        $offert = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]),
            [$this->ligne('Geste commercial', 'ponctuel', '1', '5000.00', '100'), $this->ligne('Abonnement', 'mensuel', '1', '10000.00')]);
        $this->connecter($this->comptable, $this->a);
        $this->refus($f([], (int) $offert->id), 'devis', 'ponctuel entièrement remisé');

        $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
        $this->refus($f(['numero' => 'FA-26-0002']), 'devis', 'double facturation');
        $d2 = $this->devisMixte($client);
        $this->connecter($this->comptable, $this->a);
        $this->refus($f(['numero' => 'FA-26-0001'], (int) $d2->id), 'numero', 'numéro déjà utilisé');
        self::assertSame(1, Facture::query()->count());
        self::assertSame(1, DB::table('facturations_devis_026')->count());
    }

    public function test_seule_la_comptabilite_facture(): void
    {
        $d = $this->devisMixte();
        foreach ([$this->commercial, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->fact->facturer($interdit, (int) $d->id, $this->saisie());
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        self::assertSame(0, Facture::query()->count());
        $this->connecter($this->direction, $this->a);
        self::assertSame('FA-26-0001', $this->fact->facturer($this->direction, (int) $d->id, $this->saisie())->numero);
        // Un acteur ne peut agir qu'au nom de l'utilisateur authentifié.
        $d2 = $this->devisMixte();
        $this->connecter($this->commercial, $this->a);
        try {
            $this->fact->facturer($this->comptable, (int) $d2->id, $this->saisie(['numero' => 'FA-26-0009']));
            self::fail('403 attendu');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    public function test_client_manquant_choix_existant_ou_creation_reservee_a_la_direction(): void
    {
        $existant = $this->client($this->a, 'CLI1', 'Client existant');
        $prospect = $this->prospect($this->a, 'Nouveau client SARL');
        $d = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospect]), [$this->ligne('Matériel', 'ponctuel', '1', '10000.00')]);
        $this->connecter($this->comptable, $this->a);
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie()), 'client_id', 'ni client ni création');
        try {
            $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['creer_client' => true, 'client_code' => 'NVX1']));
            self::fail('403 attendu : seule la direction crée un client');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertSame(0, Client::query()->where('code', 'NVX1')->count());

        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->fact->facturer($this->direction, (int) $d->id, $this->saisie(['creer_client' => true, 'client_code' => 'CLI1'])), 'client_code', 'code déjà pris');
        $facture = $this->fact->facturer($this->direction, (int) $d->id, $this->saisie(['creer_client' => true, 'client_code' => 'NVX1']));
        $nouveau = Client::query()->where('code', 'NVX1')->firstOrFail();
        self::assertSame([(int) $nouveau->id, 'Nouveau client SARL'], [(int) $facture->client_id, $nouveau->nom]);
        self::assertSame((int) $nouveau->id, (int) $d->fresh()->client_id);
        self::assertSame((int) $nouveau->id, (int) DB::table('prospects')->where('id', $prospect)->value('client_id'));

        $prospect2 = $this->prospect($this->a, 'Autre prospect');
        $d2 = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospect2]), [$this->ligne('Matériel', 'ponctuel', '1', '20000.00')]);
        $this->connecter($this->comptable, $this->a);
        $f2 = $this->fact->facturer($this->comptable, (int) $d2->id, $this->saisie(['numero' => 'FA-26-0002', 'client_id' => $existant]));
        self::assertSame($existant, (int) $f2->client_id);
    }

    public function test_les_restrictions_par_module_022_sappliquent_a_la_facturation(): void
    {
        $d = $this->devisMixte();
        DB::table('restrictions_roles_modules_022')->insert(['societe_id' => $this->a, 'role' => 'comptable', 'module' => 'facturation',
            'restriction' => 'lecture', 'created_at' => now(), 'updated_at' => now()]);
        $this->connecter($this->comptable, $this->a);
        try {
            $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
            self::fail('403 attendu : module facturation en lecture seule pour ce rôle');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        $this->http($this->comptable, $this->a)->get('/facturation/devis')->assertOk();
        $this->http($this->comptable, $this->a)->post('/facturation/devis/'.$d->id, $this->saisie())->assertForbidden();
        self::assertSame(0, Facture::query()->count());
    }

    public function test_contrat_et_facture_se_partagent_le_devis_sans_chevauchement(): void
    {
        $client = $this->client($this->a);
        $d = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), $this->lignesMixtes());
        $this->connecter($this->commercial, $this->a);
        $contrat = $this->svc->convertir($this->commercial, (int) $d->id, ['periodicite' => 'mensuel', 'date_debut' => now()->toDateString()]);
        $this->connecter($this->comptable, $this->a);
        $facture = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
        $recurrentHt = '30000.00';
        self::assertSame($recurrentHt, ContratClient::query()->findOrFail($contrat->id)->montant_ht_previsionnel);
        self::assertSame($d->fresh()->total_ht, (string) \Brick\Math\BigDecimal::of(Facture::query()->findOrFail($facture->id)->montant_ht)->plus($recurrentHt)->toScale(2),
            'facture (ponctuel) + une période mensuelle (récurrent) = total HT du devis');
    }

    public function test_isolation_stricte_entre_societes(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, $this->fact->requete(null)->count());
        self::assertSame(['lignes' => [], 'ht' => '0.00', 'tva' => '0.00'], $this->fact->ponctuel((int) $d->id));
        $this->expectException(ModelNotFoundException::class);
        $this->fact->facturer($this->directionB, (int) $d->id, $this->saisie());
    }

    public function test_indicateur_a_facturer_par_societe_et_pour_le_groupe(): void
    {
        $client = $this->client($this->a);
        $clientB = $this->client($this->b, 'CLB1');
        $annee = ['date_devis' => '2097-03-01', 'date_validite' => '2097-12-31'];
        $dA = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client] + $annee), $this->lignesMixtes());
        $commercialB = $this->membre('commercial', $this->b);
        $this->devisAccepte($commercialB, $this->b, $this->donnees(['client_id' => $clientB] + $annee), [$this->ligne('Matériel', 'ponctuel', '1', '70000.00', '0', '0')]);
        $this->devisAccepte($commercialB, $this->b, $this->donnees(['client_id' => $clientB] + $annee), [$this->ligne('Abonnement', 'mensuel', '1', '10000.00')]);

        $g = $this->svc->syntheseGroupe(2097);
        self::assertSame([2, '300000.00'], [$g['total']['a_facturer'], $g['total']['a_facturer_ht']], 'les devis sans ligne ponctuelle ne comptent pas');
        $this->connecter($this->comptable, $this->a);
        $this->fact->facturer($this->comptable, (int) $dA->id, $this->saisie());
        $g = $this->svc->syntheseGroupe(2097);
        self::assertSame([1, '70000.00'], [$g['total']['a_facturer'], $g['total']['a_facturer_ht']]);
        $this->connecter($this->commercial, $this->a);
        self::assertSame([0, '0.00'], [$this->svc->synthese(2097)['a_facturer'], $this->svc->synthese(2097)['a_facturer_ht']]);
    }

    public function test_contraintes_sql_du_lien_de_facturation(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $f = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
        $d2 = $this->devisMixte();
        $base = ['societe_id' => $this->a, 'devis_id' => $d2->id, 'facture_id' => $f->id, 'montant_ht' => '1.00', 'montant_tva' => '0.00'];
        foreach (['facture déjà liée à un autre devis' => $base,
            'devis déjà facturé' => array_merge($base, ['devis_id' => $d->id, 'facture_id' => $f->id + 1000]),
            'montant nul' => array_merge($base, ['facture_id' => $f->id + 1001, 'montant_ht' => '0.00'])] as $cas => $ligne) {
            try {
                DB::table('facturations_devis_026')->insert($ligne);
                self::fail('Contrainte attendue : '.$cas);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_de_la_comptabilite(): void
    {
        $client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
        $d = $this->devisMixte($client);
        $this->http($this->comptable, $this->a)->get('/facturation/devis')->assertOk()->assertSee('Devis à facturer')->assertSee($d->numero);
        $this->http($this->comptable, $this->a)->get('/facturation/devis/'.$d->id.'/nouvelle')->assertOk()->assertSee('Installation')->assertSee('Câblage')->assertDontSee('Télésurveillance');
        $this->http($this->commercial, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Transmettre à la comptabilité');
        $this->http($this->comptable, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Créer la facture');

        $this->http($this->comptable, $this->a)->post('/facturation/devis/'.$d->id, ['numero' => '', 'date_facture' => now()->toDateString()])->assertSessionHasErrors('numero');
        self::assertSame(0, Facture::query()->count());
        $rep = $this->http($this->comptable, $this->a)->post('/facturation/devis/'.$d->id, ['numero' => 'FA-HTTP-1', 'date_facture' => now()->toDateString(), 'delai_jours' => '45']);
        $facture = Facture::query()->where('numero', 'FA-HTTP-1')->firstOrFail();
        $rep->assertRedirect('/factures/'.$facture->id);
        self::assertSame(['230000.00', '36000.00', 45], [$facture->montant_ht, $facture->tva, (int) $facture->delai_jours]);
        $this->http($this->comptable, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('facture FA-HTTP-1')->assertDontSee('Créer la facture');
        $this->http($this->comptable, $this->a)->get('/facturation/devis/'.$d->id.'/nouvelle')->assertRedirect('/facturation/devis');
        $this->http($this->comptable, $this->a)->post('/facturation/devis/'.$d->id, ['numero' => 'FA-HTTP-2', 'date_facture' => now()->toDateString()])->assertSessionHasErrors('devis');
        $this->http($this->comptable, $this->a)->get('/facturation/devis?statut=facture')->assertOk()->assertSee('FA-HTTP-1');
        $this->http($this->comptable, $this->a)->get('/factures/'.$facture->id)->assertOk();
    }

    public function test_droits_et_isolation_par_requetes_http(): void
    {
        $d = $this->devisMixte();
        $corps = ['numero' => 'FA-X', 'date_facture' => now()->toDateString()];
        $this->http($this->commercial, $this->a)->get('/facturation/devis')->assertForbidden();
        $this->http($this->commercial, $this->a)->post('/facturation/devis/'.$d->id, $corps)->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->get('/facturation/devis')->assertOk();
        $this->http($this->lecteurGroupe, $this->a)->post('/facturation/devis/'.$d->id, $corps)->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/facturation/devis/'.$d->id.'/nouvelle')->assertNotFound();
        $this->http($this->directionB, $this->b)->post('/facturation/devis/'.$d->id, $corps)->assertNotFound();
        self::assertSame(0, Facture::query()->count());
        self::assertSame(200, $this->http($this->comptable, $this->a)->get('/factures/nouvelle')->getStatusCode(), 'les routes de factures existantes restent intactes');
    }

    public function test_collaborateur_comptable_dune_societe_prestataire_facture_pour_la_cliente(): void
    {
        $d = $this->devisMixte();
        $aurion = $this->membre('comptable', $this->p, $this->p);
        $nexora = $this->membre('commercial', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'comptabilite');
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'commercial');

        $this->http($aurion, $this->a)->get('/facturation/devis')->assertOk()->assertSee($d->numero);
        $this->http($aurion, $this->a)->post('/facturation/devis/'.$d->id, ['numero' => 'FA-AUR-1', 'date_facture' => now()->toDateString()])->assertRedirect();
        $facture = Facture::query()->where('numero', 'FA-AUR-1')->firstOrFail();
        self::assertSame($this->a, (int) $facture->societe_id, 'la facture appartient à la société cliente');
        self::assertSame($aurion->id, (int) DB::table('facturations_devis_026')->where('devis_id', $d->id)->value('created_by'));
        // Le profil « comptabilité » n'ouvre pas le module commercial ; le profil « commercial » n'ouvre pas la facturation.
        $this->http($aurion, $this->a)->get('/commercial/devis')->assertForbidden();
        $this->http($nexora, $this->a)->get('/facturation/devis')->assertForbidden();
    }

    public function test_routes_et_chaine_de_securite(): void
    {
        foreach (['factures.devis.index' => 'GET', 'factures.devis.create' => 'GET', 'factures.devis.store' => 'POST'] as $nom => $methode) {
            $route = Route::getRoutes()->getByName($nom);
            self::assertNotNull($route, $nom);
            self::assertContains($methode, $route->methods(), $nom);
            $mw = $route->gatherMiddleware();
            self::assertContains('auth', $mw, $nom);
            self::assertContains(VerifierMfaFortitude::class, $mw, $nom);
            self::assertContains(LectureGroupeSeulement::class, $mw, $nom);
            self::assertSame('facturation', \App\Support\ModulesSocietes022::moduleRoute($nom), $nom);
        }
        self::assertStringStartsWith('facturation/devis', Route::getRoutes()->getByName('factures.devis.index')->uri());
    }
}
