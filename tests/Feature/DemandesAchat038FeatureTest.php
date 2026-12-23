<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\DemandesAchat038;
use App\Services\DemandeursAchat038;
use App\Services\ParametresAchats038;
use App\Support\AccesAchats038;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class DemandesAchat038FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private DemandesAchat038 $achats;
    private DemandeursAchat038 $demandeurs;
    private ParametresAchats038 $parametres;
    private User $coursier;
    private User $autreCoursier;
    private User $lecteur;
    private int $agence;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('038');
        $this->achats = app(DemandesAchat038::class);
        $this->demandeurs = app(DemandeursAchat038::class);
        $this->parametres = app(ParametresAchats038::class);
        $this->agence = (int) DB::table('agences')->insertGetId(['societe_id' => $this->a, 'code' => 'TANA', 'nom' => 'Agence Antananarivo', 'actif' => 1]);
        $this->coursier = $this->membre('lecteur', $this->a);
        $this->autreCoursier = $this->membre('lecteur', $this->a);
        $this->lecteur = $this->membre('lecteur', $this->a);
        $this->connecter($this->direction, $this->a);
        $this->demandeurs->ajouter($this->direction, $this->coursier->id, $this->agence);
        $this->demandeurs->ajouter($this->direction, $this->autreCoursier->id, null);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function demande(?User $acteur = null, array $sur = []): int
    {
        $acteur ??= $this->coursier;
        $this->connecter($acteur, $this->a);

        return $this->achats->creer($acteur, $sur + ['objet' => 'Cartouches d’encre pour l’agence', 'montant_estime' => '120000', 'categorie' => 'fournitures']);
    }

    private function approuvee(array $sur = [], ?string $montantAutorise = null): int
    {
        $id = $this->demande(null, $sur);
        $this->connecter($this->direction, $this->a);
        $this->achats->approuver($this->direction, $id, $montantAutorise);

        return $id;
    }

    private function statut(int $id): string
    {
        return (string) DB::table('demandes_achat_038')->where('id', $id)->value('statut');
    }

    // ---------------------------------------------------------------- droits et demandeurs

    public function test_matrice_des_droits(): void
    {
        // demander, voirTout, valider, verifier, gerer, limite
        $attendu = ['coursier' => [$this->coursier, true, false, false, false, false, true], 'direction' => [$this->direction, true, true, true, true, true, false],
            'comptable' => [$this->comptable, true, true, false, true, false, false], 'stock' => [$this->stock, true, false, false, false, false, false],
            'lecteur non demandeur' => [$this->lecteur, false, false, false, false, false, false], 'groupe lecture' => [$this->lecteurGroupe, false, true, false, false, false, false],
            'groupe complet' => [$this->admin, false, true, true, true, true, false]];
        foreach ($attendu as $nom => [$u, $dem, $tout, $val, $ver, $ger, $lim]) {
            $this->connecter($u, $this->a);
            self::assertSame([$dem, $tout, $val, $ver, $ger, $lim], [AccesAchats038::demander($u), AccesAchats038::voirTout($u), AccesAchats038::valider($u), AccesAchats038::verifier($u),
                AccesAchats038::gerer($u), AccesAchats038::demandeurLimite($u)], $nom);
        }
        $this->connecter($this->directionB, $this->a);
        self::assertFalse(AccesAchats038::voir($this->directionB));
        self::assertFalse(AccesAchats038::voir(null));
    }

    public function test_gestion_des_demandeurs(): void
    {
        $this->connecter($this->direction, $this->a);
        $eligibles = $this->demandeurs->eligibles($this->direction)->pluck('id')->map(fn ($i) => (int) $i)->all();
        self::assertContains((int) $this->lecteur->id, $eligibles);
        self::assertNotContains((int) $this->coursier->id, $eligibles, 'déjà demandeur');
        self::assertNotContains((int) $this->stock->id, $eligibles, 'rôle de gestion');
        self::assertNotContains((int) $this->admin->id, $eligibles, 'accès groupe');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, $this->stock->id, null), 'user_id', 'rôle de gestion');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, $this->direction->id, null), 'user_id', 'direction');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, $this->coursier->id, null), 'user_id', 'déjà demandeur');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, 999999999, null), 'user_id', 'compte inconnu');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, $this->lecteur->id, 999999999), 'agence_id', 'agence inconnue');
        $this->refus(fn () => $this->demandeurs->ajouter($this->direction, $this->directionB->id, null), 'user_id', 'compte d’une autre société');
        $id = $this->demandeurs->ajouter($this->direction, $this->lecteur->id, $this->agence);
        $this->connecter($this->lecteur, $this->a);
        self::assertTrue(AccesAchats038::demandeurLimite($this->lecteur));
        $this->connecter($this->direction, $this->a);
        $this->demandeurs->changer($this->direction, $id, false, $this->agence);
        $this->connecter($this->lecteur, $this->a);
        self::assertFalse(AccesAchats038::demandeurLimite($this->lecteur));
        self::assertFalse(AccesAchats038::demander($this->lecteur));
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'demandeurs_achat_038')->where('row_id', $id)->count());
        foreach ([$this->comptable, $this->stock, $this->coursier] as $intrus) {
            $this->connecter($intrus, $this->a);
            try {
                $this->demandeurs->ajouter($intrus, $this->lecteur->id, null);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    // ---------------------------------------------------------------- création

    public function test_creation_numero_agence_et_validations(): void
    {
        $id = $this->demande();
        $d = DB::table('demandes_achat_038')->find($id);
        self::assertSame(['demandee', sprintf('DA-%d-%05d', now()->year, $id), $this->agence, $this->a, 0], [$d->statut, $d->numero, (int) $d->agence_id, (int) $d->societe_id, (int) $d->auto_approuvee]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'demandes_achat_038')->where('row_id', $id)->where('action', 'create')->count());
        $c = fn (array $sur) => fn () => $this->achats->creer($this->coursier, $sur + ['objet' => 'Papier A4', 'montant_estime' => '50000']);
        $this->connecter($this->coursier, $this->a);
        $this->refus($c(['objet' => 'ab']), 'objet', 'objet trop court');
        $this->refus($c(['objet' => str_repeat('a', 201)]), 'objet', 'objet trop long');
        foreach (['0', '-5', 'abc', '', '10000000000', '12,345'] as $mauvais) {
            $this->refus($c(['montant_estime' => $mauvais]), 'montant_estime', 'montant '.$mauvais);
        }
        $this->refus($c(['categorie' => 'luxe']), 'categorie', 'catégorie inconnue');
        $this->refus($c(['urgence' => 'immediate']), 'urgence', 'urgence inconnue');
        $this->refus($c(['agence_id' => 999999999]), 'agence_id', 'agence inconnue');
        $this->refus($c(['justification' => str_repeat('a', 501)]), 'justification', 'justification trop longue');
        $ok = $this->achats->creer($this->coursier, ['objet' => 'Carburant moto', 'montant_estime' => '35 000,50', 'urgence' => 'urgente', 'categorie' => 'carburant', 'fournisseur' => 'Jovenna']);
        self::assertSame('35000.50', (string) DB::table('demandes_achat_038')->where('id', $ok)->value('montant_estime'));
    }

    public function test_seuls_les_demandeurs_et_les_roles_de_gestion_peuvent_demander(): void
    {
        $this->connecter($this->lecteur, $this->a);
        foreach ([$this->lecteur, $this->lecteurGroupe, $this->admin] as $intrus) {
            $this->connecter($intrus, $this->a);
            try {
                $this->achats->creer($intrus, ['objet' => 'Tentative', 'montant_estime' => '1000']);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        foreach ([$this->stock, $this->comptable, $this->direction] as $ok) {
            self::assertGreaterThan(0, $this->demande($ok, ['objet' => 'Achat de '.$ok->nom]));
        }
    }

    // ---------------------------------------------------------------- décision

    public function test_approbation_montant_autorise_et_refus(): void
    {
        $id = $this->demande();
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->achats->approuver($this->direction, $id, '999999'), 'montant_autorise', 'plus que demandé');
        $this->refus(fn () => $this->achats->approuver($this->direction, $id, '0'), 'montant_autorise', 'montant nul');
        $this->achats->approuver($this->direction, $id, '100000');
        $d = DB::table('demandes_achat_038')->find($id);
        self::assertSame(['approuvee', '100000.00', $this->direction->id, now()->addDays(14)->toDateString()], [$d->statut, (string) $d->montant_autorise, (int) $d->decide_par, (string) $d->valide_jusqu_au]);
        $this->refus(fn () => $this->achats->approuver($this->direction, $id, null), 'statut', 'déjà traitée');
        $this->refus(fn () => $this->achats->refuser($this->direction, $id, 'Trop tard'), 'statut', 'refus après approbation');

        $sans = $this->demande();
        $this->connecter($this->direction, $this->a);
        $this->achats->approuver($this->direction, $sans, '');
        self::assertSame('120000.00', (string) DB::table('demandes_achat_038')->where('id', $sans)->value('montant_autorise'), 'sans montant : le montant demandé');

        $refus = $this->demande();
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->achats->refuser($this->direction, $refus, ' '), 'motif_decision', 'motif obligatoire');
        $this->achats->refuser($this->direction, $refus, 'Budget épuisé ce mois-ci');
        $r = DB::table('demandes_achat_038')->find($refus);
        self::assertSame(['refusee', 'Budget épuisé ce mois-ci'], [$r->statut, $r->motif_decision]);
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'demandes_achat_038')->where('row_id', $refus)->count());
    }

    public function test_seule_la_direction_decide(): void
    {
        $id = $this->demande();
        foreach ([$this->comptable, $this->stock, $this->coursier, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus, $this->a);
            foreach ([fn () => $this->achats->approuver($intrus, $id, null), fn () => $this->achats->refuser($intrus, $id, 'Motif valide')] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        $this->connecter($this->admin, $this->a);
        $this->achats->approuver($this->admin, $id, null);
        self::assertSame('approuvee', $this->statut($id));
    }

    public function test_approbation_automatique_sous_le_seuil(): void
    {
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->parametres->enregistrer($this->direction, 'abc', 14), 'seuil_approbation_auto', 'seuil invalide');
        $this->refus(fn () => $this->parametres->enregistrer($this->direction, '1000', 0), 'validite_jours', 'validité nulle');
        $this->refus(fn () => $this->parametres->enregistrer($this->direction, '1000', 61), 'validite_jours', 'validité excessive');
        $this->connecter($this->comptable, $this->a);
        try {
            $this->parametres->enregistrer($this->comptable, '1000', 14);
            self::fail('403 attendu');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        $this->connecter($this->direction, $this->a);
        $this->parametres->enregistrer($this->direction, '50 000', 7);
        self::assertSame(['50000.00', 7], [$this->parametres->lire($this->a)['seuil_approbation_auto'], $this->parametres->lire($this->a)['validite_jours']]);

        $petit = $this->demande(null, ['montant_estime' => '40000']);
        $d = DB::table('demandes_achat_038')->find($petit);
        self::assertSame(['approuvee', 1, '40000.00', null, now()->addDays(7)->toDateString()], [$d->statut, (int) $d->auto_approuvee, (string) $d->montant_autorise, $d->decide_par, (string) $d->valide_jusqu_au]);
        self::assertSame('approuvee', $this->statut($this->demande(null, ['montant_estime' => '50000'])), 'le seuil est inclusif');
        self::assertSame('demandee', $this->statut($this->demande(null, ['montant_estime' => '50000.01'])));
        $this->connecter($this->direction, $this->a);
        $this->parametres->enregistrer($this->direction, '0', 14);
        self::assertSame('demandee', $this->statut($this->demande(null, ['montant_estime' => '1000'])), 'seuil 0 : jamais automatique');
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'parametres_achats_038')->count());
    }

    public function test_annulation(): void
    {
        $mienne = $this->demande();
        $autre = $this->demande($this->autreCoursier);
        $this->connecter($this->coursier, $this->a);
        try {
            $this->achats->annuler($this->coursier, $autre);
            self::fail('403 attendu : demande d’un autre');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        $this->achats->annuler($this->coursier, $mienne);
        self::assertSame('annulee', $this->statut($mienne));
        $this->refus(fn () => $this->achats->annuler($this->coursier, $mienne), 'statut', 'déjà annulée');

        $approuvee = $this->approuvee();
        $this->connecter($this->coursier, $this->a);
        $this->refus(fn () => $this->achats->annuler($this->coursier, $approuvee), 'statut', 'le demandeur ne retire pas une autorisation');
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->achats->annuler($this->direction, $approuvee, ''), 'motif_decision', 'motif obligatoire pour la direction');
        $this->achats->annuler($this->direction, $approuvee, 'Besoin couvert par le stock central');
        self::assertSame('annulee', $this->statut($approuvee));
    }

    // ---------------------------------------------------------------- achat et justificatif

    public function test_declaration_d_achat_et_depassement(): void
    {
        $id = $this->approuvee([], '100000');
        $this->connecter($this->coursier, $this->a);
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '0', 'reference_piece' => 'FAC-1']), 'montant_reel', 'montant nul');
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '90000', 'reference_piece' => 'ab']), 'reference_piece', 'pièce obligatoire');
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '90000', 'reference_piece' => 'FAC-1', 'achat_le' => now()->addDay()->toDateString()]), 'achat_le', 'achat futur');
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '90000', 'reference_piece' => 'FAC-1', 'achat_le' => now()->subDays(3)->toDateString()]), 'achat_le', 'avant l’autorisation');
        $this->connecter($this->autreCoursier, $this->a);
        try {
            $this->achats->acheter($this->autreCoursier, $id, ['montant_reel' => '90000', 'reference_piece' => 'FAC-1']);
            self::fail('403 attendu : demande d’un autre');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        $this->connecter($this->coursier, $this->a);
        $this->achats->acheter($this->coursier, $id, ['montant_reel' => '90 000', 'reference_piece' => 'FAC-2026-77']);
        $d = DB::table('demandes_achat_038')->find($id);
        self::assertSame(['achetee', '90000.00', 'FAC-2026-77', 0, now()->toDateString()], [$d->statut, (string) $d->montant_reel, $d->reference_piece, (int) $d->depassement, (string) $d->achat_le]);
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '90000', 'reference_piece' => 'FAC-2']), 'statut', 'déjà acheté');

        $depasse = $this->approuvee([], '100000');
        $this->connecter($this->coursier, $this->a);
        $this->achats->acheter($this->coursier, $depasse, ['montant_reel' => '100000.01', 'reference_piece' => 'sans reçu : marché informel']);
        self::assertSame(1, (int) DB::table('demandes_achat_038')->where('id', $depasse)->value('depassement'));
        $nonApprouvee = $this->demande();
        $this->connecter($this->coursier, $this->a);
        $this->refus(fn () => $this->achats->acheter($this->coursier, $nonApprouvee, ['montant_reel' => '1000', 'reference_piece' => 'FAC-3']), 'statut', 'non approuvée');
    }

    public function test_une_autorisation_expiree_ne_permet_plus_d_acheter(): void
    {
        $id = $this->approuvee();
        DB::table('demandes_achat_038')->where('id', $id)->update(['valide_jusqu_au' => now()->subDay()->toDateString()]);
        $this->connecter($this->coursier, $this->a);
        $this->refus(fn () => $this->achats->acheter($this->coursier, $id, ['montant_reel' => '1000', 'reference_piece' => 'FAC-9']), 'statut', 'autorisation expirée');
        self::assertSame('approuvee', $this->statut($id));
        self::assertSame(0, $this->achats->resume($this->coursier)['a_acheter'], 'une autorisation expirée n’est plus « à acheter »');
    }

    public function test_verification_du_justificatif(): void
    {
        $normal = $this->approuvee([], '100000');
        $depasse = $this->approuvee([], '100000');
        $this->connecter($this->coursier, $this->a);
        $this->achats->acheter($this->coursier, $normal, ['montant_reel' => '95000', 'reference_piece' => 'FAC-A']);
        $this->achats->acheter($this->coursier, $depasse, ['montant_reel' => '130000', 'reference_piece' => 'FAC-B']);
        foreach ([$this->stock, $this->coursier, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus, $this->a);
            try {
                $this->achats->verifier($intrus, $normal);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->comptable, $this->a);
        $this->refus(fn () => $this->achats->verifier($this->comptable, $depasse), 'statut', 'dépassement : direction seulement');
        $this->achats->verifier($this->comptable, $normal);
        self::assertSame('verifiee', $this->statut($normal));
        $this->refus(fn () => $this->achats->verifier($this->comptable, $normal), 'statut', 'déjà vérifié');
        $this->connecter($this->direction, $this->a);
        $this->achats->verifier($this->direction, $depasse);
        self::assertSame($this->direction->id, (int) DB::table('demandes_achat_038')->where('id', $depasse)->value('verifie_par'));
        $encours = $this->demande();
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->achats->verifier($this->direction, $encours), 'statut', 'pas encore acheté');
    }

    // ---------------------------------------------------------------- visibilité

    public function test_visibilite_des_demandes_et_resume(): void
    {
        $this->demande($this->coursier);
        $this->demande($this->autreCoursier);
        $this->demande($this->stock);
        $this->connecter($this->coursier, $this->a);
        self::assertSame(1, $this->achats->liste($this->coursier)->count());
        $this->connecter($this->stock, $this->a);
        self::assertSame(1, $this->achats->liste($this->stock)->count());
        foreach ([$this->direction, $this->comptable, $this->lecteurGroupe, $this->admin] as $u) {
            $this->connecter($u, $this->a);
            self::assertSame(3, $this->achats->liste($u)->count());
        }
        $this->connecter($this->direction, $this->a);
        self::assertSame(3, $this->achats->resume($this->direction)['a_valider']);
        $this->connecter($this->coursier, $this->a);
        self::assertSame(1, $this->achats->resume($this->coursier)['a_valider']);
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, $this->achats->liste($this->directionB)->count(), 'isolation entre sociétés');
        $id = DB::table('demandes_achat_038')->where('demandeur_id', $this->coursier->id)->value('id');
        try {
            $this->achats->approuver($this->directionB, (int) $id, null);
            self::fail('404 attendu');
        } catch (HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    public function test_la_base_garde_la_coherence(): void
    {
        $id = $this->demande();
        foreach ([['statut' => 'approuvee'], ['montant_autorise' => '999999.00'], ['statut' => 'refusee'], ['statut' => 'achetee', 'montant_autorise' => '1000.00', 'decide_le' => now(), 'valide_jusqu_au' => now()->toDateString(), 'decide_par' => $this->direction->id],
            ['montant_estime' => '0'], ['statut' => 'verifiee']] as $incoherent) {
            try {
                DB::table('demandes_achat_038')->where('id', $id)->update($incoherent);
                self::fail('contrainte attendue');
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- écrans et confinement

    public function test_le_demandeur_est_confine_aux_achats(): void
    {
        $this->http($this->coursier, $this->a)->get('/achats')->assertOk()->assertSee('Nouvelle demande');
        $this->http($this->coursier, $this->a)->get('/achats/nouvelle')->assertOk();
        foreach (['/', '/clients', '/operations/garde', '/rh', '/groupe/gouvernance', '/commercial/apporteurs', '/operations/alarmes'] as $url) {
            $this->http($this->coursier, $this->a)->get($url)->assertRedirect(route('achats.index'));
        }
        $this->http($this->coursier, $this->a)->getJson('/clients')->assertForbidden();
        $this->http($this->coursier, $this->a)->get('/achats/reglages')->assertForbidden();
        $page = $this->http($this->coursier, $this->a)->get('/achats')->assertOk();
        $page->assertDontSee('Gouvernance groupe')->assertDontSee('Dossiers du personnel')->assertDontSee('Réglages');
        $this->http($this->coursier, $this->a)->get('/compte/mot-de-passe')->assertOk();

        $this->connecter($this->direction, $this->a);
        $this->demandeurs->changer($this->direction, (int) DB::table('demandeurs_achat_038')->where('user_id', $this->coursier->id)->value('id'), false, null);
        $this->http($this->coursier, $this->a)->get('/')->assertOk();
        $this->http($this->direction, $this->a)->get('/')->assertOk()->assertSee('Demandes d’achat');
        $this->http($this->lecteur, $this->a)->get('/')->assertOk()->assertDontSee('Demandes d’achat');
    }

    public function test_parcours_complet_par_formulaires(): void
    {
        $this->http($this->lecteur, $this->a)->post('/achats', ['objet' => 'Tentative', 'montant_estime' => '1000'])->assertForbidden();
        $this->http($this->coursier, $this->a)->post('/achats', ['objet' => '', 'montant_estime' => '1000'])->assertSessionHasErrors('objet');
        $this->http($this->coursier, $this->a)->post('/achats', ['objet' => 'Pneu moto de livraison', 'montant_estime' => '85000', 'urgence' => 'urgente', 'categorie' => 'entretien'])->assertRedirect(route('achats.index'));
        $id = (int) DB::table('demandes_achat_038')->value('id');
        $this->http($this->coursier, $this->a)->get('/achats')->assertSee('Pneu moto de livraison')->assertSee('URGENT')->assertSee('Annuler ma demande');
        $this->http($this->direction, $this->a)->get('/achats')->assertSee('À valider')->assertSee('Approuver')->assertSee('Refuser');
        $this->http($this->coursier, $this->a)->post("/achats/{$id}/approuver", [])->assertForbidden();
        $this->http($this->direction, $this->a)->post("/achats/{$id}/refuser", ['motif_decision' => ''])->assertSessionHasErrors('motif_decision');
        $this->http($this->direction, $this->a)->post("/achats/{$id}/approuver", ['montant_autorise' => '80000'])->assertRedirect(route('achats.index'));
        $this->http($this->coursier, $this->a)->get('/achats')->assertSee('Approuvée : achat autorisé')->assertSee('J’ai acheté')->assertSee('80 000 MGA');
        $this->http($this->coursier, $this->a)->post("/achats/{$id}/acheter", ['montant_reel' => '78000', 'reference_piece' => ''])->assertSessionHasErrors('reference_piece');
        $this->http($this->coursier, $this->a)->post("/achats/{$id}/acheter", ['montant_reel' => '78000', 'reference_piece' => 'REC-2026-15'])->assertRedirect(route('achats.index'));
        $this->http($this->stock, $this->a)->post("/achats/{$id}/verifier")->assertForbidden();
        $this->http($this->comptable, $this->a)->get('/achats')->assertSee('Justificatif vérifié')->assertSee('Justificatifs à vérifier');
        $this->http($this->comptable, $this->a)->post("/achats/{$id}/verifier")->assertRedirect(route('achats.index'));
        self::assertSame('verifiee', $this->statut($id));
        $this->http($this->direction, $this->a)->get('/achats')->assertSee('Dépenses du mois')->assertSee('78 000 MGA');
    }

    public function test_reglages_http(): void
    {
        foreach ([$this->comptable, $this->stock, $this->coursier, $this->lecteurGroupe] as $intrus) {
            $this->http($intrus, $this->a)->get('/achats/reglages')->assertForbidden();
        }
        $this->http($this->direction, $this->a)->get('/achats/reglages')->assertOk()->assertSee('Approbation automatique')->assertSee($this->lecteur->nom);
        $this->http($this->direction, $this->a)->post('/achats/reglages/parametres', ['seuil_approbation_auto' => '30000', 'validite_jours' => '10'])->assertRedirect(route('achats.reglages'));
        self::assertSame('30000.00', $this->parametres->lire($this->a)['seuil_approbation_auto']);
        $this->http($this->direction, $this->a)->post('/achats/reglages/parametres', ['seuil_approbation_auto' => 'x', 'validite_jours' => '10'])->assertSessionHasErrors('seuil_approbation_auto');
        $this->http($this->direction, $this->a)->post('/achats/reglages/demandeurs', ['user_id' => $this->lecteur->id, 'agence_id' => $this->agence])->assertRedirect(route('achats.reglages'));
        $id = (int) DB::table('demandeurs_achat_038')->where('user_id', $this->lecteur->id)->value('id');
        $this->http($this->direction, $this->a)->post("/achats/reglages/demandeurs/{$id}", ['actif' => '0', 'agence_id' => ''])->assertRedirect(route('achats.reglages'));
        self::assertSame(0, (int) DB::table('demandeurs_achat_038')->where('id', $id)->value('actif'));
        $this->http($this->direction, $this->a)->post('/achats/reglages/demandeurs', ['user_id' => $this->stock->id])->assertSessionHasErrors('user_id');
    }
}
