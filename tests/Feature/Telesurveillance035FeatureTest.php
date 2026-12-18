<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AbonneAlarme035;
use App\Models\ActionAlarme035;
use App\Models\Alarme035;
use App\Models\ContactUrgence035;
use App\Models\User;
use App\Services\AbonnesAlarme035;
use App\Services\Alarmes035;
use App\Services\IndicateursAlarmes035;
use App\Services\MandatsService024;
use App\Support\AccesAlarmes035;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class Telesurveillance035FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private AbonnesAlarme035 $abonnes;
    private Alarmes035 $alarmes;
    private User $operateur;
    private int $clientA;
    private int $siteA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('035');
        $this->abonnes = app(AbonnesAlarme035::class);
        $this->alarmes = app(Alarmes035::class);
        $this->operateur = $this->membre('intervenant', $this->a);
        $this->clientA = $this->nouveauClient($this->a);
        $this->siteA = $this->nouveauSite($this->a, $this->clientA, 'Boutique Analakely');
        $this->connecter($this->direction, $this->a);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function abonne(array $sur = [], ?int $site = null): AbonneAlarme035
    {
        $this->connecter($this->direction, $this->a);

        return $this->abonnes->creer($this->direction, $sur + ['site_client_id' => $site ?? $this->siteA, 'numero_abonne' => 'AB-001']);
    }

    private function contact(AbonneAlarme035 $a, string $nom = 'M. Rakoto'): ContactUrgence035
    {
        $this->connecter($this->direction, $this->a);

        return $this->abonnes->ajouterContact($this->direction, $a->id, ['nom' => $nom, 'telephone' => '+261 34 11 111 11', 'lien' => 'responsable']);
    }

    private function alarme(AbonneAlarme035 $a, string $type = 'intrusion', array $sur = []): Alarme035
    {
        $this->connecter($this->operateur, $this->a);

        return $this->alarmes->recevoir($this->operateur, $sur + ['abonne_id' => $a->id, 'type' => $type, 'recu_le' => now()->subMinutes(5)->format('Y-m-d H:i:s')]);
    }

    private function prise(Alarme035 $al): Alarme035
    {
        $this->connecter($this->operateur, $this->a);

        return $this->alarmes->prendreEnCharge($this->operateur, $al->id);
    }

    private function appel(Alarme035 $al, ContactUrgence035 $c, string $resultat): void
    {
        $this->connecter($this->operateur, $this->a);
        $this->alarmes->journaliser($this->operateur, $al->id, ['type' => 'appel_contact', 'contact_id' => $c->id, 'resultat' => $resultat]);
    }

    // ---------------------------------------------------------------- droits

    public function test_matrice_des_droits(): void
    {
        $prestataire = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        self::assertTrue(DB::table('user_societes')->where('user_id', $prestataire->id)->where('societe_id', $this->a)->where('role', 'intervenant')->whereNotNull('mandat_id')->exists(), 'précondition : accès dérivé');
        $lecteur = $this->membre('lecteur', $this->a);
        // voir, traiter, gerer, definir mot de passe, afficher mot de passe
        $attendu = ['direction' => [$this->direction, true, true, true, true, true], 'intervenant direct' => [$this->operateur, true, true, false, false, true],
            'lecteur' => [$lecteur, true, false, false, false, false], 'stock' => [$this->stock, false, false, false, false, false], 'comptable' => [$this->comptable, false, false, false, false, false],
            'groupe lecture' => [$this->lecteurGroupe, true, false, false, false, false], 'groupe complet' => [$this->admin, true, true, true, false, false],
            'intervenant par mandat' => [$prestataire, true, true, false, false, false]];
        foreach ($attendu as $nom => [$u, $v, $t, $g, $d, $r]) {
            $this->connecter($u, $this->a);
            self::assertSame([$v, $t, $g, $d, $r], [AccesAlarmes035::voir($u), AccesAlarmes035::traiter($u), AccesAlarmes035::gerer($u), AccesAlarmes035::definirMotDePasse($u), AccesAlarmes035::afficherMotDePasse($u)], $nom);
        }
        $this->connecter($this->directionB, $this->a);
        self::assertFalse(AccesAlarmes035::voir($this->directionB), 'direction d’une autre société');
        self::assertFalse(AccesAlarmes035::voir(null));
    }

    // ---------------------------------------------------------------- abonnés et contacts

    public function test_creation_de_l_abonne_audit_et_validations(): void
    {
        $a = $this->abonne(['numero_abonne' => ' ab-001 ', 'transmetteur_reference' => 'GSM-4411']);
        self::assertSame(['AB-001', 'actif', $this->a], [$a->numero_abonne, $a->statut, (int) $a->societe_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'abonnes_alarme_035')->where('row_id', $a->id)->where('action', 'create')->count());
        $site2 = $this->nouveauSite($this->a, $this->clientA, 'Entrepôt');
        $autreClient = $this->nouveauClient($this->a, 'Autre client');
        $contratAutre = $this->nouveauContrat($this->a, $autreClient);
        $c = fn (array $sur, ?int $site = null) => fn () => $this->abonnes->creer($this->direction, $sur + ['site_client_id' => $site ?? $site2, 'numero_abonne' => 'AB-002']);
        $this->refus($c([], $this->siteA), 'site_client_id', 'site déjà abonné');
        $this->refus($c(['site_client_id' => 999999999]), 'site_client_id', 'site inconnu');
        $this->refus($c(['numero_abonne' => 'ab-001']), 'numero_abonne', 'numéro en doublon');
        $this->refus($c(['numero_abonne' => '#!']), 'numero_abonne', 'numéro invalide');
        $this->refus($c(['contrat_id' => $contratAutre]), 'contrat_id', 'contrat d’un autre client');
        $this->refus($c(['consignes_operateur' => str_repeat('a', 1001)]), 'consignes_operateur', 'consignes trop longues');
        $this->refus($c(['transmetteur_reference' => str_repeat('a', 81)]), 'transmetteur_reference', 'transmetteur trop long');
        $ok = $this->abonnes->creer($this->direction, ['site_client_id' => $site2, 'numero_abonne' => 'AB-002', 'contrat_id' => $this->nouveauContrat($this->a, $this->clientA)]);
        self::assertNotNull($ok->contrat_id);
    }

    public function test_seule_la_direction_gere_les_abonnes_et_isolation(): void
    {
        $a = $this->abonne();
        foreach ([$this->operateur, $this->stock, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus, $this->a);
            foreach ([fn () => $this->abonnes->creer($intrus, ['site_client_id' => $this->siteA, 'numero_abonne' => 'X']), fn () => $this->abonnes->modifier($intrus, $a->id, ['numero_abonne' => 'Y']),
                fn () => $this->abonnes->ajouterContact($intrus, $a->id, ['nom' => 'N', 'telephone' => '123456'])] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, AbonneAlarme035::query()->count());
        $siteB = $this->nouveauSite($this->b, $this->nouveauClient($this->b));
        $b = $this->abonnes->creer($this->directionB, ['site_client_id' => $siteB, 'numero_abonne' => 'AB-001']);
        self::assertSame($this->b, (int) $b->societe_id);
        $this->refus(fn () => $this->abonnes->creer($this->directionB, ['site_client_id' => $this->siteA, 'numero_abonne' => 'AB-777']), 'site_client_id', 'site d’une autre société');
    }

    public function test_contacts_d_urgence(): void
    {
        $a = $this->abonne();
        $c1 = $this->contact($a, 'Premier');
        $c2 = $this->contact($a, 'Deuxième');
        self::assertSame([1, 2], [(int) $c1->ordre, (int) $c2->ordre]);
        $this->refus(fn () => $this->abonnes->ajouterContact($this->direction, $a->id, ['nom' => '', 'telephone' => '0341111111']), 'nom', 'nom vide');
        $this->refus(fn () => $this->abonnes->ajouterContact($this->direction, $a->id, ['nom' => 'X', 'telephone' => 'abc']), 'telephone', 'téléphone invalide');
        $this->refus(fn () => $this->abonnes->ajouterContact($this->direction, $a->id, ['nom' => 'X', 'telephone' => '0341111111', 'lien' => 'ami']), 'lien', 'lien inconnu');
        for ($i = 3; $i <= 10; $i++) {
            $this->contact($a, 'Contact '.$i);
        }
        $this->refus(fn () => $this->abonnes->ajouterContact($this->direction, $a->id, ['nom' => 'Onzième', 'telephone' => '0341111111']), 'nom', 'dix contacts maximum');
        $this->abonnes->changerEtatContact($this->direction, $a->id, $c1->id, false);
        self::assertSame(0, (int) ContactUrgence035::query()->findOrFail($c1->id)->actif);
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'contacts_urgence_035')->whereIn('row_id', [$c1->id])->count());
    }

    // ---------------------------------------------------------------- mot de passe verbal

    public function test_mot_de_passe_verbal_chiffre_et_jamais_journalise(): void
    {
        $a = $this->abonne();
        $this->refus(fn () => $this->abonnes->definirMotDePasse($this->direction, $a->id, 'abc'), 'mot_de_passe_verbal', 'trop court');
        $this->abonnes->definirMotDePasse($this->direction, $a->id, 'Tamatave-Soleil-77');
        $brut = (string) DB::table('abonnes_alarme_035')->where('id', $a->id)->value('mot_de_passe_chiffre');
        self::assertNotSame('', $brut);
        self::assertStringNotContainsString('Tamatave', $brut);
        self::assertSame('Tamatave-Soleil-77', Crypt::decryptString($brut));
        foreach (DB::table('audit_log')->where('table_name', 'abonnes_alarme_035')->get() as $ligne) {
            self::assertStringNotContainsString('Tamatave', (string) $ligne->apres.(string) $ligne->avant);
            self::assertStringNotContainsString($brut, (string) $ligne->apres.(string) $ligne->avant);
            self::assertStringNotContainsString('mot_de_passe_chiffre', (string) $ligne->apres.(string) $ligne->avant);
        }
        foreach (DB::table('security_events')->get() as $e) {
            self::assertStringNotContainsString('Tamatave', (string) $e->metadata);
        }
        self::assertTrue(DB::table('security_events')->where('event_type', 'telesurveillance.mot_de_passe_defini')->exists());
        self::assertArrayNotHasKey('mot_de_passe_chiffre', AbonneAlarme035::query()->findOrFail($a->id)->toArray());
        $liste = $this->abonnes->liste([])->first();
        self::assertSame(1, (int) $liste->mot_de_passe_defini);
        self::assertArrayNotHasKey('mot_de_passe_chiffre', (array) $liste->getAttributes());
    }

    public function test_affichage_du_mot_de_passe_regles_et_trace(): void
    {
        $a = $this->abonne();
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->abonnes->revelerMotDePasse($this->direction, $a->id), 'mot_de_passe_verbal', 'aucun mot de passe défini');
        $this->abonnes->definirMotDePasse($this->direction, $a->id, 'Code-Sentinelle-9');
        self::assertSame('Code-Sentinelle-9', $this->abonnes->revelerMotDePasse($this->direction, $a->id));
        self::assertSame(1, DB::table('security_events')->where('event_type', 'telesurveillance.mot_de_passe_affiche')->where('user_id', $this->direction->id)->count());

        $this->connecter($this->operateur, $this->a);
        $this->refus(fn () => $this->abonnes->revelerMotDePasse($this->operateur, $a->id), 'mot_de_passe_verbal', 'intervenant sans alarme ouverte');
        $al = $this->alarme($a);
        self::assertSame('Code-Sentinelle-9', $this->abonnes->revelerMotDePasse($this->operateur, $a->id, $al->id));
        self::assertSame(2, DB::table('security_events')->where('event_type', 'telesurveillance.mot_de_passe_affiche')->count());

        $lecteur = $this->membre('lecteur', $this->a);
        $prestataire = $this->membre('intervenant', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        foreach ([$lecteur, $this->stock, $this->admin, $this->lecteurGroupe, $prestataire] as $intrus) {
            $this->connecter($intrus, $this->a);
            try {
                $this->abonnes->revelerMotDePasse($intrus, $a->id);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->operateur, $this->a);
        try {
            $this->abonnes->definirMotDePasse($this->operateur, $a->id, 'Nouveau-Code-12');
            self::fail('403 attendu : seule la direction définit');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        DB::table('abonnes_alarme_035')->where('id', $a->id)->update(['mot_de_passe_chiffre' => 'illisible']);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->abonnes->revelerMotDePasse($this->direction, $a->id), 'mot_de_passe_verbal', 'secret illisible');
    }

    // ---------------------------------------------------------------- réception et traitement

    public function test_reception_priorite_et_validations(): void
    {
        $a = $this->abonne();
        $al = $this->alarme($a, 'panique');
        self::assertSame([1, 60, 'nouvelle'], [(int) $al->priorite, (int) $al->delai_cible_secondes, $al->statut]);
        self::assertSame([2, 120], [(int) $this->alarme($a, 'intrusion')->priorite, 120]);
        self::assertSame(4, (int) $this->alarme($a, 'test')->priorite);
        $c = fn (array $sur) => fn () => $this->alarmes->recevoir($this->operateur, $sur + ['abonne_id' => $a->id, 'type' => 'technique']);
        $this->connecter($this->operateur, $this->a);
        $this->refus($c(['type' => 'ovni']), 'type', 'type inconnu');
        $this->refus($c(['abonne_id' => 999999999]), 'abonne_id', 'abonné inconnu');
        $this->refus($c(['zone' => str_repeat('z', 61)]), 'zone', 'zone trop longue');
        $this->refus($c(['recu_le' => now()->addHour()->format('Y-m-d H:i:s')]), 'recu_le', 'réception future');
        $this->refus($c(['recu_le' => now()->subHours(49)->format('Y-m-d H:i:s')]), 'recu_le', 'réception trop ancienne');
        $this->refus($c(['recu_le' => 'hier soir']), 'recu_le', 'date invalide');
        $this->refus($this->alarmeDoublon($a), 'type', 'doublon récent');
    }

    private function alarmeDoublon(AbonneAlarme035 $a): callable
    {
        return fn () => $this->alarmes->recevoir($this->operateur, ['abonne_id' => $a->id, 'type' => 'intrusion', 'recu_le' => now()->subMinutes(4)->format('Y-m-d H:i:s')]);
    }

    public function test_abonnement_non_actif_et_droits_de_reception(): void
    {
        $a = $this->abonne();
        $this->abonnes->changerStatut($this->direction, $a->id, 'suspendu');
        $this->connecter($this->operateur, $this->a);
        $this->refus(fn () => $this->alarmes->recevoir($this->operateur, ['abonne_id' => $a->id, 'type' => 'intrusion']), 'abonne_id', 'abonnement suspendu');
        $lecteur = $this->membre('lecteur', $this->a);
        foreach ([$lecteur, $this->stock, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus, $this->a);
            try {
                $this->alarmes->recevoir($intrus, ['abonne_id' => $a->id, 'type' => 'intrusion']);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_prise_en_charge_et_levee_de_doute(): void
    {
        $a = $this->abonne();
        $c = $this->contact($a);
        $al = $this->alarme($a);
        $this->connecter($this->operateur, $this->a);
        $this->refus(fn () => $this->alarmes->journaliser($this->operateur, $al->id, ['type' => 'note', 'commentaire' => 'test']), 'statut', 'action avant prise en charge');
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $al->id, 'sans_suite', 'Rien à signaler'), 'statut', 'clôture avant prise en charge');
        $p = $this->prise($al);
        self::assertSame(['en_traitement', $this->operateur->id], [$p->statut, (int) $p->operateur_id]);
        self::assertNotNull($p->prise_en_charge_le);
        $this->refus(fn () => $this->alarmes->prendreEnCharge($this->operateur, $al->id), 'statut', 'déjà prise en charge');

        $j = fn (array $d) => fn () => $this->alarmes->journaliser($this->operateur, $al->id, $d);
        $this->refus($j(['type' => 'danse']), 'type', 'action inconnue');
        $this->refus($j(['type' => 'appel_contact', 'resultat' => 'joint']), 'contact_id', 'contact obligatoire');
        $this->refus($j(['type' => 'appel_contact', 'contact_id' => 999999999, 'resultat' => 'joint']), 'contact_id', 'contact inconnu');
        $this->refus($j(['type' => 'appel_contact', 'contact_id' => $c->id]), 'resultat', 'résultat obligatoire');
        $this->refus($j(['type' => 'appel_site', 'resultat' => 'peut-etre']), 'resultat', 'résultat inconnu');
        $this->refus($j(['type' => 'forces_ordre']), 'commentaire', 'commentaire obligatoire');
        $this->refus($j(['type' => 'note', 'commentaire' => str_repeat('a', 501)]), 'commentaire', 'commentaire trop long');
        $this->connecter($this->direction, $this->a);
        $this->abonnes->changerEtatContact($this->direction, $a->id, $c->id, false);
        $this->connecter($this->operateur, $this->a);
        $this->refus($j(['type' => 'appel_contact', 'contact_id' => $c->id, 'resultat' => 'joint']), 'contact_id', 'contact désactivé');
        $this->connecter($this->direction, $this->a);
        $this->abonnes->changerEtatContact($this->direction, $a->id, $c->id, true);

        $this->appel($al, $c, 'injoignable');
        self::assertSame('levee_doute', Alarme035::query()->findOrFail($al->id)->statut);
        $this->connecter($this->operateur, $this->a);
        $this->alarmes->journaliser($this->operateur, $al->id, ['type' => 'intervention', 'commentaire' => 'Patrouille Sentinel envoyée']);
        $apres = Alarme035::query()->findOrFail($al->id);
        self::assertSame('intervention', $apres->statut);
        self::assertNotNull($apres->intervention_demandee_le);
        $this->alarmes->journaliser($this->operateur, $al->id, ['type' => 'arrivee_site', 'commentaire' => 'Équipe sur place']);
        self::assertSame('intervention', Alarme035::query()->findOrFail($al->id)->statut);
        self::assertSame(['prise_en_charge', 'appel_contact', 'intervention', 'arrivee_site'], ActionAlarme035::query()->where('alarme_id', $al->id)->orderBy('id')->pluck('type')->all());
        self::assertFalse(Schema::hasColumn('actions_alarme_035', 'updated_at'), 'le journal est un historique non modifiable');
    }

    public function test_regles_de_cloture(): void
    {
        $a = $this->abonne();
        $c = $this->contact($a);
        $fausse = $this->alarme($a, 'intrusion');
        $this->prise($fausse);
        $this->connecter($this->operateur, $this->a);
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'fausse_alarme', 'Déclenchement intempestif'), 'resultat', 'fausse alarme sans vérification');
        $this->appel($fausse, $c, 'injoignable');
        $this->connecter($this->operateur, $this->a);
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'fausse_alarme', 'Déclenchement intempestif'), 'resultat', 'contact injoignable ne vérifie rien');
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'alarme_confirmee', 'Intrusion avérée'), 'resultat', 'confirmée sans intervention');
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'bizarre', 'Commentaire valide'), 'resultat', 'résultat inconnu');
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'sans_suite', ' '), 'commentaire_cloture', 'commentaire obligatoire');
        $this->appel($fausse, $c, 'mot_de_passe_correct');
        $this->connecter($this->operateur, $this->a);
        $f = $this->alarmes->cloturer($this->operateur, $fausse->id, 'fausse_alarme', 'Erreur de manipulation du client');
        self::assertSame(['cloturee', 'fausse_alarme'], [$f->statut, $f->resultat]);
        self::assertNotNull($f->cloture_le);
        $this->refus(fn () => $this->alarmes->cloturer($this->operateur, $fausse->id, 'sans_suite', 'Encore une fois'), 'statut', 'déjà clôturée');
        $this->refus(fn () => $this->alarmes->journaliser($this->operateur, $fausse->id, ['type' => 'note', 'commentaire' => 'Trop tard']), 'statut', 'journal fermé');
        self::assertSame('cloture', ActionAlarme035::query()->where('alarme_id', $fausse->id)->orderByDesc('id')->value('type'));

        $vraie = $this->alarme($a, 'panique', ['recu_le' => now()->subMinutes(2)->format('Y-m-d H:i:s')]);
        $this->prise($vraie);
        $this->connecter($this->operateur, $this->a);
        $this->alarmes->journaliser($this->operateur, $vraie->id, ['type' => 'intervention', 'commentaire' => 'Équipe d’intervention envoyée']);
        self::assertSame('alarme_confirmee', $this->alarmes->cloturer($this->operateur, $vraie->id, 'alarme_confirmee', 'Agression maîtrisée par l’équipe')->resultat);
        self::assertGreaterThanOrEqual(2, DB::table('audit_log')->where('table_name', 'alarmes_035')->where('row_id', $vraie->id)->count());
    }

    public function test_changement_d_etat_de_l_abonne_refuse_avec_alarme_ouverte(): void
    {
        $a = $this->abonne();
        $al = $this->alarme($a);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->abonnes->changerStatut($this->direction, $a->id, 'resilie'), 'statut', 'alarme ouverte');
        $this->prise($al);
        $this->connecter($this->operateur, $this->a);
        $this->alarmes->cloturer($this->operateur, $al->id, 'sans_suite', 'Contrôle sans objet');
        $this->connecter($this->direction, $this->a);
        $this->abonnes->changerStatut($this->direction, $a->id, 'suspendu');
        self::assertSame('suspendu', AbonneAlarme035::query()->findOrFail($a->id)->statut);
        $this->abonnes->changerStatut($this->direction, $a->id, 'actif');
        $nouvelle = $this->alarme($a, 'intrusion');
        self::assertSame('nouvelle', $nouvelle->statut, 'une nouvelle alarme est possible après la clôture');
    }

    public function test_la_base_garde_la_coherence_des_alarmes(): void
    {
        $a = $this->abonne();
        $al = $this->alarme($a);
        foreach ([['statut' => 'cloturee'], ['statut' => 'en_traitement'], ['statut' => 'nouvelle', 'resultat' => 'test']] as $incoherent) {
            try {
                DB::table('alarmes_035')->where('id', $al->id)->update($incoherent);
                self::fail('contrainte attendue');
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- indicateurs

    public function test_indicateurs(): void
    {
        $a = $this->abonne();
        $site2 = $this->nouveauSite($this->a, $this->clientA, 'Entrepôt');
        $b = $this->abonne(['numero_abonne' => 'AB-002'], $site2);
        $c = $this->contact($a);
        $this->alarme($a, 'intrusion', ['recu_le' => now()->subMinutes(10)->format('Y-m-d H:i:s')]);
        $this->alarme($b, 'test', ['recu_le' => now()->subMinutes(10)->format('Y-m-d H:i:s')]);
        for ($i = 0; $i < 3; $i++) {
            $al = $this->alarme($a, 'technique', ['recu_le' => now()->subHours(2 + $i)->format('Y-m-d H:i:s')]);
            $this->prise($al);
            $this->appel($al, $c, 'joint');
            $this->connecter($this->operateur, $this->a);
            $this->alarmes->cloturer($this->operateur, $al->id, 'fausse_alarme', 'Faux déclenchement');
            DB::table('alarmes_035')->where('id', $al->id)->update(['prise_en_charge_le' => now()->subHours(2 + $i)->addSeconds(30)->format('Y-m-d H:i:s'), 'cloture_le' => now()->subHour()->format('Y-m-d H:i:s')]);
        }
        $this->connecter($this->operateur, $this->a);
        $i = app(IndicateursAlarmes035::class)->lire();
        self::assertSame([2, 2, 1], [$i['ouvertes'], $i['nouvelles'], $i['hors_delai']], 'seule l’intrusion de plus de 10 minutes dépasse sa cible de 2 minutes');
        self::assertSame([5, 3], [$i['total_30j'], $i['fausses_30j']]);
        self::assertSame(100.0, $i['taux_fausses']);
        self::assertSame(30, $i['delai_moyen']);
        self::assertSame(100.0, $i['respect_delai']);
        self::assertSame([['abonne_id' => $a->id, 'numero_abonne' => 'AB-001', 'site' => 'Boutique Analakely', 'client' => 'Hôtel Soleil', 'n' => 3, 'a_traiter' => true]], $i['sites_fausses']);
    }

    // ---------------------------------------------------------------- écrans

    public function test_ecrans_et_droits_http(): void
    {
        $a = $this->abonne();
        $this->contact($a);
        $al = $this->alarme($a);
        $lecteur = $this->membre('lecteur', $this->a);
        foreach (['/operations/alarmes', '/operations/alarmes/historique', '/operations/alarmes/abonnes', "/operations/alarmes/abonnes/{$a->id}", "/operations/alarmes/{$al->id}"] as $url) {
            foreach ([$this->direction, $this->operateur, $lecteur, $this->admin, $this->lecteurGroupe] as $u) {
                $this->http($u, $this->a)->get($url)->assertOk();
            }
            foreach ([$this->stock, $this->comptable] as $intrus) {
                $this->http($intrus, $this->a)->get($url)->assertForbidden();
            }
        }
        $this->http($this->operateur, $this->a)->get('/operations/alarmes/nouvelle')->assertOk();
        $this->http($lecteur, $this->a)->get('/operations/alarmes/nouvelle')->assertForbidden();
        $this->http($this->operateur, $this->a)->get('/operations/alarmes/abonnes/nouveau')->assertForbidden();
        $this->http($this->direction, $this->a)->get('/operations/alarmes/abonnes/nouveau')->assertOk();
        $this->http($this->direction, $this->a)->get('/operations/alarmes')->assertSee('Enregistrer une alarme')->assertSee('Boutique Analakely');
        $this->http($this->direction, $this->a)->get('/')->assertSee('Télésurveillance (Aegis)');
        $this->http($this->stock, $this->a)->get('/')->assertDontSee('Télésurveillance (Aegis)');
        $this->http($this->directionB, $this->a)->get('/operations/alarmes')->assertForbidden();
    }

    public function test_le_module_operations_desactive_ferme_la_telesurveillance(): void
    {
        $this->http($this->direction, $this->a)->get('/operations/alarmes')->assertOk();
        DB::table('modules_societes_022')->updateOrInsert(['societe_id' => $this->a, 'module' => 'operations'], ['actif' => 0, 'updated_by' => $this->admin->id]);
        $this->http($this->direction, $this->a)->get('/operations/alarmes')->assertForbidden();
        $this->http($this->operateur, $this->a)->get('/operations/alarmes/historique')->assertForbidden();
    }

    public function test_parcours_complet_par_formulaires(): void
    {
        $this->http($this->operateur, $this->a)->post('/operations/alarmes/abonnes', ['site_client_id' => $this->siteA, 'numero_abonne' => 'AB-100'])->assertForbidden();
        $this->http($this->direction, $this->a)->post('/operations/alarmes/abonnes', ['site_client_id' => $this->siteA, 'numero_abonne' => 'AB-100', 'consignes_operateur' => 'Boutique ouverte 8h-18h'])->assertRedirect();
        $a = AbonneAlarme035::query()->where('numero_abonne', 'AB-100')->firstOrFail();
        $this->http($this->direction, $this->a)->post("/operations/alarmes/abonnes/{$a->id}/contacts", ['nom' => 'Mme Rasoa', 'telephone' => '+261 32 22 222 22', 'lien' => 'proprietaire'])->assertRedirect();
        $contact = ContactUrgence035::query()->where('abonne_id', $a->id)->firstOrFail();
        $this->http($this->direction, $this->a)->post("/operations/alarmes/abonnes/{$a->id}/mot-de-passe", ['mot_de_passe_verbal' => 'Hibiscus-Bleu-31'])->assertRedirect();
        $page = $this->http($this->direction, $this->a)->get("/operations/alarmes/abonnes/{$a->id}")->assertOk();
        $page->assertDontSee('Hibiscus-Bleu-31')->assertSee('Un mot de passe est défini');

        $this->http($this->operateur, $this->a)->post('/operations/alarmes', ['abonne_id' => $a->id, 'type' => 'intrusion', 'zone' => 'Porte arrière'])->assertRedirect();
        $al = Alarme035::query()->firstOrFail();
        $this->http($this->operateur, $this->a)->post("/operations/alarmes/{$al->id}/prise-en-charge")->assertRedirect(route('operations.alarmes.show', $al->id));
        $reveal = $this->followingRedirects()->http($this->operateur, $this->a)->post("/operations/alarmes/abonnes/{$a->id}/mot-de-passe/afficher", ['alarme' => $al->id]);
        $reveal->assertOk()->assertSee('Hibiscus-Bleu-31');
        $this->http($this->operateur, $this->a)->get("/operations/alarmes/{$al->id}")->assertOk()->assertDontSee('Hibiscus-Bleu-31');
        $this->http($this->operateur, $this->a)->post("/operations/alarmes/{$al->id}/actions", ['type' => 'appel_contact', 'contact_id' => $contact->id, 'resultat' => 'mot_de_passe_correct'])->assertRedirect();
        $this->http($this->operateur, $this->a)->post("/operations/alarmes/{$al->id}/cloture", ['resultat' => 'fausse_alarme'])->assertSessionHasErrors('commentaire_cloture');
        $this->http($this->operateur, $this->a)->post("/operations/alarmes/{$al->id}/cloture", ['resultat' => 'fausse_alarme', 'commentaire_cloture' => 'Le client a déclenché par erreur'])->assertRedirect();
        self::assertSame(['cloturee', 'fausse_alarme'], [Alarme035::query()->findOrFail($al->id)->statut, Alarme035::query()->findOrFail($al->id)->resultat]);
        $this->http($this->operateur, $this->a)->get("/operations/alarmes/{$al->id}")->assertSee('Journal')->assertSee('Mme Rasoa');
        self::assertSame(1, DB::table('security_events')->where('event_type', 'telesurveillance.mot_de_passe_affiche')->count());
    }
}
