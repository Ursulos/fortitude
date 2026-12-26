<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\NotificationsFortitude039;
use App\Models\User;
use App\Services\AbonnesAlarme035;
use App\Services\Alarmes035;
use App\Services\CongesRh034;
use App\Services\DemandesAchat038;
use App\Services\DemandeursAchat038;
use App\Services\EnvoiNotifications039;
use App\Services\InterventionsSentinel037;
use App\Services\MandatsService024;
use App\Services\Notifications039;
use App\Services\SalariesRh034;
use App\Services\VehiculesGarde033;
use App\Services\AgentsGarde030;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class Notifications039FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private Notifications039 $notif;
    private User $coursier;
    private User $operateur;
    private User $juridique;
    private User $sentinelStock;
    private int $abonne;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
        $this->preparerBase('039');
        $this->notif = app(Notifications039::class);
        $this->coursier = $this->membre('lecteur', $this->a);
        $this->operateur = $this->membre('intervenant', $this->a);
        $this->juridique = $this->membre('juridique', $this->a);
        $this->sentinelStock = $this->membre('stock', $this->p, $this->p);
        $this->connecter($this->direction, $this->a);
        app(DemandeursAchat038::class)->ajouter($this->direction, $this->coursier->id, null);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    /** @return list<string> */
    private function cles(User $u, ?int $societe = null): array
    {
        return array_column($this->notif->elements((int) $u->id, $societe ?? $this->a), 'cle');
    }

    private function element(User $u, string $debutCle, ?int $societe = null): ?array
    {
        foreach ($this->notif->elements((int) $u->id, $societe ?? $this->a) as $e) {
            if (str_starts_with($e['cle'], $debutCle)) {
                return $e;
            }
        }

        return null;
    }

    private function demandeAchat(array $sur = []): int
    {
        $this->connecter($this->coursier, $this->a);

        return app(DemandesAchat038::class)->creer($this->coursier, $sur + ['objet' => 'Cartouches d’encre', 'montant_estime' => '120000']);
    }

    private function abonne(): int
    {
        if (isset($this->abonne)) {
            return $this->abonne;
        }
        $client = $this->nouveauClient($this->a, 'Hôtel Soleil');
        $site = $this->nouveauSite($this->a, $client, 'Hôtel Soleil — réception');
        $this->connecter($this->direction, $this->a);

        return $this->abonne = (int) app(AbonnesAlarme035::class)->creer($this->direction, ['site_client_id' => $site, 'numero_abonne' => 'AB-039'])->id;
    }

    private function alarme(string $type = 'intrusion', int $minutes = 1): int
    {
        $abonne = $this->abonne();
        $this->connecter($this->operateur, $this->a);

        return (int) app(Alarmes035::class)->recevoir($this->operateur, ['abonne_id' => $abonne, 'type' => $type, 'recu_le' => now()->subMinutes($minutes)->format('Y-m-d H:i:s')])->id;
    }

    // ---------------------------------------------------------------- achats

    public function test_achats_direction_demandeur_et_verification(): void
    {
        $normale = $this->demandeAchat(['objet' => 'Papier A4']);
        $urgente = $this->demandeAchat(['objet' => 'Pneu moto', 'urgence' => 'urgente']);
        $cles = $this->cles($this->direction);
        self::assertSame(['achat-a-valider-'.$urgente, 'achat-a-valider-'.$normale], $cles, 'l’urgente d’abord');
        self::assertSame([3, 2], [$this->element($this->direction, 'achat-a-valider-'.$urgente)['niveau'], $this->element($this->direction, 'achat-a-valider-'.$normale)['niveau']]);
        foreach ([$this->comptable, $this->stock, $this->coursier, $this->operateur] as $autre) {
            self::assertSame([], $this->cles($autre), 'seule la direction valide');
        }

        $this->connecter($this->direction, $this->a);
        app(DemandesAchat038::class)->approuver($this->direction, $normale, '100000');
        app(DemandesAchat038::class)->refuser($this->direction, $urgente, 'Budget épuisé');
        self::assertSame([], $this->cles($this->direction));
        $autorise = $this->element($this->coursier, 'achat-autorise-');
        self::assertSame([1, true], [$autorise['niveau'], $autorise['actionnable']]);
        self::assertStringContainsString('100 000 MGA', $autorise['message']);
        $refus = $this->element($this->coursier, 'achat-refusee-');
        self::assertSame([2, false], [$refus['niveau'], $refus['actionnable']]);
        self::assertStringContainsString('Budget épuisé', $refus['message']);

        $this->notif->marquerLue($this->coursier, $refus['cle']);
        self::assertNull($this->element($this->coursier, 'achat-refusee-'), 'une information lue disparaît');
        self::assertNotNull($this->element($this->coursier, 'achat-autorise-'), 'un élément à traiter ne disparaît pas parce qu’on l’a lu');
        $this->notif->marquerLue($this->coursier, $autorise['cle']);
        self::assertNotNull($this->element($this->coursier, 'achat-autorise-'));

        DB::table('demandes_achat_038')->where('id', $normale)->update(['valide_jusqu_au' => now()->addDays(2)->toDateString()]);
        self::assertSame(2, $this->element($this->coursier, 'achat-autorise-')['niveau'], 'proche de l’expiration');
        DB::table('demandes_achat_038')->where('id', $normale)->update(['valide_jusqu_au' => now()->subDay()->toDateString()]);
        self::assertNull($this->element($this->coursier, 'achat-autorise-'), 'autorisation expirée');
        DB::table('demandes_achat_038')->where('id', $normale)->update(['valide_jusqu_au' => now()->addDays(10)->toDateString()]);

        $this->connecter($this->coursier, $this->a);
        app(DemandesAchat038::class)->acheter($this->coursier, $normale, ['montant_reel' => '90000', 'reference_piece' => 'FAC-1']);
        self::assertNull($this->element($this->coursier, 'achat-autorise-'));
        foreach ([$this->direction, $this->comptable] as $verificateur) {
            self::assertSame([1], [$this->element($verificateur, 'achat-a-verifier-')['niveau']]);
        }
        $depasse = $this->demandeAchat(['objet' => 'Réparation', 'montant_estime' => '50000']);
        $this->connecter($this->direction, $this->a);
        app(DemandesAchat038::class)->approuver($this->direction, $depasse, null);
        $this->connecter($this->coursier, $this->a);
        app(DemandesAchat038::class)->acheter($this->coursier, $depasse, ['montant_reel' => '60000', 'reference_piece' => 'FAC-2']);
        self::assertNotNull(collect($this->notif->elements((int) $this->direction->id, $this->a))->firstWhere('cle', 'achat-a-verifier-'.$depasse), 'la direction voit le dépassement');
        self::assertNull(collect($this->notif->elements((int) $this->comptable->id, $this->a))->firstWhere('cle', 'achat-a-verifier-'.$depasse), 'le comptable ne peut pas le vérifier');
        $this->connecter($this->direction, $this->a);
        app(DemandesAchat038::class)->verifier($this->direction, $normale);
        self::assertNull(collect($this->notif->elements((int) $this->comptable->id, $this->a))->firstWhere('cle', 'achat-a-verifier-'.$normale));
    }

    // ---------------------------------------------------------------- alarmes et interventions

    public function test_alarmes_a_prendre_en_charge_et_hors_delai(): void
    {
        $frais = $this->alarme('intrusion', 0);
        $e = $this->element($this->operateur, 'alarme-nouvelle-');
        self::assertSame([3, true, false], [$e['niveau'], $e['actionnable'], str_contains($e['titre'], 'HORS DÉLAI')]);
        self::assertSame($this->cles($this->operateur), $this->cles($this->direction));
        foreach ([$this->stock, $this->comptable, $this->coursier, $this->juridique] as $autre) {
            self::assertSame([], $this->cles($autre), 'seuls direction et intervenant sont alertés');
        }
        $retard = $this->alarme('panique', 10);
        $titres = array_column($this->notif->elements((int) $this->operateur->id, $this->a), 'titre', 'cle');
        self::assertStringContainsString('HORS DÉLAI', $titres['alarme-nouvelle-'.$retard]);
        self::assertStringNotContainsString('HORS DÉLAI', $titres['alarme-nouvelle-'.$frais]);

        $this->connecter($this->operateur, $this->a);
        app(Alarmes035::class)->prendreEnCharge($this->operateur, $frais);
        self::assertSame(['alarme-nouvelle-'.$retard], $this->cles($this->direction));
        self::assertSame([], $this->cles($this->directionB, $this->a), 'une autre société ne reçoit rien');
    }

    public function test_interventions_entre_societes(): void
    {
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $alarme = $this->alarme('intrusion', 3);
        $this->connecter($this->operateur, $this->a);
        app(Alarmes035::class)->prendreEnCharge($this->operateur, $alarme);
        $demande = app(InterventionsSentinel037::class)->demander($this->operateur, $alarme, $this->p, 'Vérifier le portail');

        $e = $this->element($this->sentinelStock, 'interv-demande-', $this->p);
        self::assertSame([3, true], [$e['niveau'], $e['actionnable']]);
        self::assertSame('interv-demande-'.$demande, $e['cle']);
        self::assertSame([], $this->cles($this->operateur, $this->p), 'l’équipe d’Aegis n’est pas destinataire côté Sentinel');
        DB::table('mandats_service_024')->where('societe_cliente_id', $this->a)->update(['actif' => 0]);
        self::assertSame([], $this->cles($this->sentinelStock, $this->p), 'mandat révoqué');
        DB::table('mandats_service_024')->where('societe_cliente_id', $this->a)->update(['actif' => 1]);

        $sentinelDirection = $this->membre('direction', $this->p, $this->p);
        $this->connecter($sentinelDirection, $this->p);
        $agent = app(AgentsGarde030::class)->creer($sentinelDirection, ['matricule' => 'AG-39', 'nom' => 'Rakoto', 'prenom' => 'Jean', 'date_entree' => '2025-01-01']);
        $this->connecter($this->sentinelStock, $this->p);
        app(InterventionsSentinel037::class)->accepter($this->sentinelStock, $demande, $agent->id, null, 15);
        self::assertSame([], $this->cles($this->sentinelStock, $this->p));
        $reponse = $this->element($this->operateur, 'interv-'.$demande.'-acceptee');
        self::assertSame([1, false], [$reponse['niveau'], $reponse['actionnable']]);
        self::assertStringContainsString('15 min', $reponse['message']);
        app(InterventionsSentinel037::class)->arrivee($this->sentinelStock, $demande);
        self::assertNull($this->element($this->operateur, 'interv-'.$demande.'-acceptee'), 'seul l’état courant est signalé');
        self::assertNotNull($this->element($this->operateur, 'interv-'.$demande.'-sur_place'));
    }

    public function test_refus_d_intervention_est_signale_comme_urgent(): void
    {
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $alarme = $this->alarme('intrusion', 3);
        $this->connecter($this->operateur, $this->a);
        app(Alarmes035::class)->prendreEnCharge($this->operateur, $alarme);
        $demande = app(InterventionsSentinel037::class)->demander($this->operateur, $alarme, $this->p, null);
        $this->connecter($this->sentinelStock, $this->p);
        app(InterventionsSentinel037::class)->refuser($this->sentinelStock, $demande, 'Aucune équipe disponible');
        $e = $this->element($this->operateur, 'interv-'.$demande.'-refusee');
        self::assertSame([3, false], [$e['niveau'], $e['actionnable']]);
        self::assertStringContainsString('Aucune équipe disponible', $e['message']);
    }

    // ---------------------------------------------------------------- RH, véhicules, commissions

    public function test_rh_conges_et_contrats(): void
    {
        $this->connecter($this->juridique, $this->a);
        $rh = app(SalariesRh034::class);
        $s1 = $rh->creer($this->juridique, ['matricule' => 'S-1', 'nom' => 'Rasoa', 'prenom' => 'Marie', 'fonction' => 'Assistante', 'type_contrat' => 'cdd', 'date_entree' => now()->subMonths(5)->toDateString(), 'date_fin_contrat' => now()->addDays(5)->toDateString()]);
        $s2 = $rh->creer($this->juridique, ['matricule' => 'S-2', 'nom' => 'Rabe', 'prenom' => 'Paul', 'fonction' => 'Chauffeur', 'type_contrat' => 'cdd', 'date_entree' => now()->subMonths(5)->toDateString(), 'date_fin_contrat' => now()->addDays(20)->toDateString()]);
        $rh->creer($this->juridique, ['matricule' => 'S-3', 'nom' => 'Long', 'prenom' => 'Terme', 'fonction' => 'Agent', 'type_contrat' => 'cdd', 'date_entree' => now()->subMonths(5)->toDateString(), 'date_fin_contrat' => now()->addMonths(6)->toDateString()]);
        $niveaux = [];
        foreach ($this->notif->elements((int) $this->direction->id, $this->a) as $e) {
            if (str_starts_with($e['cle'], 'rh-contrat-')) {
                $niveaux[$e['cle']] = $e['niveau'];
            }
        }
        self::assertSame(['rh-contrat-'.$s1->id.'-'.$s1->date_fin_contrat => 3, 'rh-contrat-'.$s2->id.'-'.$s2->date_fin_contrat => 2], $niveaux);
        self::assertCount(2, array_filter($this->cles($this->juridique), fn ($c) => str_starts_with($c, 'rh-contrat-')));
        self::assertSame([], $this->cles($this->stock));
        DB::table('salaries_034')->where('id', $s2->id)->update(['statut' => 'sorti', 'date_sortie' => now()->toDateString()]);
        self::assertCount(1, array_filter($this->cles($this->direction), fn ($c) => str_starts_with($c, 'rh-contrat-')), 'un salarié sorti n’est plus signalé');

        $conge = app(CongesRh034::class)->demander($this->juridique, ['salarie_id' => $s1->id, 'type' => 'permission', 'debut' => now()->addDays(3)->toDateString(), 'fin' => now()->addDays(3)->toDateString()]);
        self::assertContains('conge-a-decider-'.$conge->id, $this->cles($this->direction));
        self::assertNotContains('conge-a-decider-'.$conge->id, $this->cles($this->juridique), 'seule la direction décide');
        $this->connecter($this->direction, $this->a);
        app(CongesRh034::class)->decider($this->direction, $conge->id, 'approuve', null);
        self::assertNotContains('conge-a-decider-'.$conge->id, $this->cles($this->direction));
    }

    public function test_vehicules_echeances(): void
    {
        $this->connecter($this->direction, $this->a);
        $svc = app(VehiculesGarde033::class);
        $v1 = $svc->creer($this->direction, ['immatriculation' => '1111 TAB', 'libelle' => 'Pick-up 1', 'type' => 'patrouille', 'kilometrage' => 100, 'assurance_jusqu_au' => now()->subDays(2)->toDateString(), 'visite_technique_jusqu_au' => now()->addDays(25)->toDateString()]);
        $v2 = $svc->creer($this->direction, ['immatriculation' => '2222 TAB', 'libelle' => 'Pick-up 2', 'type' => 'patrouille', 'kilometrage' => 100, 'assurance_jusqu_au' => now()->addDays(5)->toDateString()]);
        $retire = $svc->creer($this->direction, ['immatriculation' => '3333 TAB', 'libelle' => 'Retiré', 'type' => 'autre', 'kilometrage' => 0, 'assurance_jusqu_au' => now()->subDay()->toDateString()]);
        $svc->changerStatut($this->direction, $retire->id, 'retire');
        $niveaux = [];
        foreach ($this->notif->elements((int) $this->stock->id, $this->a) as $e) {
            if (str_starts_with($e['cle'], 'veh-')) {
                $niveaux[explode('-', $e['cle'])[1].'-'.explode('-', $e['cle'])[2]] = $e['niveau'];
            }
        }
        $attendu = [$v1->id.'-assurance_jusqu_au' => 3, $v1->id.'-visite_technique_jusqu_au' => 1, $v2->id.'-assurance_jusqu_au' => 2];
        ksort($attendu);
        ksort($niveaux);
        self::assertSame($attendu, $niveaux);
        self::assertArrayNotHasKey($retire->id.'-assurance_jusqu_au', $niveaux, 'le véhicule retiré n’apparaît pas');
        self::assertSame([], $this->cles($this->comptable));
        self::assertSame([], $this->cles($this->juridique));
    }

    public function test_commissions_a_payer(): void
    {
        $apporteur = DB::table('apporteurs_036')->insertGetId(['societe_id' => $this->a, 'code' => 'AP-1', 'nom' => 'Apporteur', 'type' => 'particulier', 'taux_commission' => '5.00', 'duree_mois' => 12]);
        $prospect = DB::table('prospects')->insertGetId(['societe_id' => $this->a, 'nom' => 'Prospect', 'statut' => 'qualifie']);
        $apport = DB::table('apports_036')->insertGetId(['societe_id' => $this->a, 'apporteur_id' => $apporteur, 'prospect_id' => $prospect, 'date_apport' => now()->subMonth()->toDateString(), 'taux_commission' => '5.00', 'duree_mois' => 12, 'statut' => 'actif', 'actif_flag' => 1]);
        self::assertSame([], $this->cles($this->direction));
        $client = $this->nouveauClient($this->a, 'Client commission');
        foreach ([1 => '100000.00', 2 => '200000.00'] as $n => $ht) {
            $facture = DB::table('factures')->insertGetId(['societe_id' => $this->a, 'client_id' => $client, 'numero' => 'F039-'.$n, 'date_facture' => now()->subDays(5)->toDateString(), 'montant_ht' => $ht, 'tva' => '0.00', 'delai_jours' => 30, 'origine' => 'facture']);
            DB::table('commissions_036')->insert(['societe_id' => $this->a, 'apport_id' => $apport, 'facture_id' => $facture, 'base_ht' => $ht, 'taux_commission' => '5.00', 'montant' => (string) ((float) $ht * 0.05), 'statut' => 'a_payer', 'calculee_le' => now()]);
        }
        foreach ([$this->direction, $this->comptable] as $u) {
            $e = $this->element($u, 'commissions-a-payer');
            self::assertStringContainsString('2 commission(s)', $e['message']);
            self::assertStringContainsString('15 000 MGA', $e['message']);
        }
        self::assertSame([], $this->cles($this->stock));
    }

    // ---------------------------------------------------------------- lecture, ordre, comptage

    public function test_lecture_duree_de_vie_et_comptage(): void
    {
        $refusee = $this->demandeAchat(['objet' => 'Achat refusé']);
        $encore = $this->demandeAchat(['objet' => 'Autre achat refusé']);
        $this->connecter($this->direction, $this->a);
        app(DemandesAchat038::class)->refuser($this->direction, $refusee, 'Non');
        app(DemandesAchat038::class)->refuser($this->direction, $encore, 'Pas maintenant');
        $a = $this->demandeAchat(['objet' => 'À valider par la direction']);
        self::assertSame(['total' => 2, 'urgents' => 0], $this->notif->compter($this->coursier));
        self::assertSame(['total' => 1, 'urgents' => 0], $this->notif->compter($this->direction));

        self::assertSame(2, $this->notif->toutLire($this->coursier, $this->a));
        self::assertSame(0, $this->notif->compter($this->coursier)['total'], 'le compteur se met à jour après la lecture');
        self::assertSame(1, $this->notif->compter($this->direction)['total'], 'tout lire ne touche pas les éléments à traiter');
        self::assertSame(0, $this->notif->toutLire($this->coursier, $this->a));

        DB::table('demandes_achat_038')->where('id', $a)->update(['statut' => 'refusee', 'decide_par' => $this->direction->id, 'decide_le' => now(), 'motif_decision' => 'Trop ancien', 'updated_at' => now()->subDays(20)]);
        self::assertSame([], $this->cles($this->coursier), 'une information de plus de 14 jours disparaît');
        self::assertSame(['total' => 0, 'urgents' => 0], $this->notif->compter($this->admin), 'accès groupe : pas de notifications');
        self::assertSame([], $this->cles($this->directionB));
    }

    public function test_ordre_urgent_d_abord(): void
    {
        $this->demandeAchat(['objet' => 'Normal']);
        $this->alarme('intrusion', 0);
        $this->demandeAchat(['objet' => 'Urgent', 'urgence' => 'urgente']);
        $niveaux = array_column($this->notif->elements((int) $this->direction->id, $this->a), 'niveau');
        $tries = $niveaux;
        rsort($tries);
        self::assertSame($tries, $niveaux);
        self::assertSame(['total' => 3, 'urgents' => 2], $this->notif->compter($this->direction));
    }

    // ---------------------------------------------------------------- écrans

    public function test_cloche_page_et_compteur_http(): void
    {
        \Illuminate\Support\Facades\Auth::forgetGuards(); // visiteur non connecté (setUp a connecté un utilisateur)
        $this->flushSession();
        $this->get('/notifications')->assertRedirect(route('connexion'));
        $this->getJson('/notifications/compteur')->assertUnauthorized();
        $this->demandeAchat(['objet' => 'Ruban adhésif', 'urgence' => 'urgente']);
        $page = $this->http($this->direction, $this->a)->get('/notifications')->assertOk();
        $page->assertSee('Demande d’achat à valider (urgente)')->assertSee('Ruban adhésif')->assertSee('Ouvrir')->assertSee('Urgent');
        $this->http($this->direction, $this->a)->get('/')->assertOk()->assertSee('cloche039', false);
        $json = $this->http($this->direction, $this->a)->getJson('/notifications/compteur')->assertOk()->assertExactJson(['total' => 1, 'urgents' => 1]);
        self::assertStringContainsString('no-store', (string) $json->headers->get('Cache-Control'));
        $this->http($this->stock, $this->a)->get('/notifications')->assertOk()->assertSee('Rien à signaler');
        $this->http($this->stock, $this->a)->getJson('/notifications/compteur')->assertExactJson(['total' => 0, 'urgents' => 0]);

        $this->connecter($this->direction, $this->a);
        $id = (int) DB::table('demandes_achat_038')->value('id');
        app(DemandesAchat038::class)->refuser($this->direction, $id, 'Pas de budget');
        $this->http($this->coursier, $this->a)->get('/notifications')->assertOk()->assertSee('Demande d’achat refusée')->assertSee('Marquer comme lu');
        $this->http($this->coursier, $this->a)->post('/notifications/lire', ['cle' => 'achat-refusee-'.$id])->assertRedirect(route('notifications.index'));
        $this->http($this->coursier, $this->a)->get('/notifications')->assertSee('Rien à signaler');
        $this->http($this->coursier, $this->a)->post('/notifications/lire', [])->assertSessionHasErrors('cle');
        $this->http($this->coursier, $this->a)->post('/notifications/tout-lire')->assertRedirect(route('notifications.index'));
    }

    public function test_le_demandeur_confine_garde_ses_notifications_et_la_cloche(): void
    {
        $this->http($this->coursier, $this->a)->get('/achats')->assertOk()->assertSee('cloche039', false);
        $this->http($this->coursier, $this->a)->get('/notifications')->assertOk();
        $this->http($this->coursier, $this->a)->get('/notifications/preferences')->assertOk();
        $this->http($this->coursier, $this->a)->get('/clients')->assertRedirect(route('achats.index'));
    }

    public function test_preferences_http(): void
    {
        $this->http($this->direction, $this->a)->get('/notifications/preferences')->assertOk()->assertSee('Recevoir les notifications par e-mail')->assertSee('n’est pas une adresse e-mail utilisable');
        $this->http($this->direction, $this->a)->post('/notifications/preferences', ['niveau_email' => '0'])->assertSessionHasErrors('niveau_email');
        $this->http($this->direction, $this->a)->post('/notifications/preferences', ['niveau_email' => '4'])->assertSessionHasErrors('niveau_email');
        $this->http($this->direction, $this->a)->post('/notifications/preferences', ['email_actif' => '1', 'niveau_email' => '3'])->assertRedirect(route('notifications.preferences'));
        $p = DB::table('preferences_notifications_039')->where('user_id', $this->direction->id)->first();
        self::assertSame([1, 3], [(int) $p->email_actif, (int) $p->niveau_email]);
        $this->http($this->direction, $this->a)->post('/notifications/preferences', ['niveau_email' => '2'])->assertRedirect();
        self::assertSame(0, (int) DB::table('preferences_notifications_039')->where('user_id', $this->direction->id)->value('email_actif'));
    }

    // ---------------------------------------------------------------- e-mail

    private function activerEmail(User $u, string $adresse, int $niveau = 2): void
    {
        DB::table('users')->where('id', $u->id)->update(['email' => $adresse]);
        DB::table('preferences_notifications_039')->updateOrInsert(['user_id' => $u->id], ['email_actif' => 1, 'niveau_email' => $niveau, 'updated_at' => now()]);
    }

    public function test_envoi_par_email_regroupe_sans_doublon(): void
    {
        Mail::fake();
        $this->activerEmail($this->direction, 'direction@entreprise.mg');
        $this->demandeAchat(['objet' => 'Pneu moto', 'urgence' => 'urgente']);
        $this->demandeAchat(['objet' => 'Papier A4']);
        $r = app(EnvoiNotifications039::class)->envoyer();
        self::assertSame([1, 2], [$r['courriels'], $r['elements']]);
        Mail::assertSent(NotificationsFortitude039::class, function (NotificationsFortitude039 $m): bool {
            $texte = $m->render();

            return $m->hasTo('direction@entreprise.mg') && count($m->elements) === 2 && $m->envelope()->subject === 'Fortitude : 2 notifications dont 1 urgente'
                && str_contains($texte, '[URGENT] Demande d’achat à valider (urgente)') && str_contains($texte, 'Pneu moto') && str_contains($texte, url('/achats'));
        });
        Mail::assertSentCount(1);
        self::assertSame(0, app(EnvoiNotifications039::class)->envoyer()['courriels'], 'rien de nouveau : aucun envoi');
        $this->demandeAchat(['objet' => 'Cartouches']);
        $r = app(EnvoiNotifications039::class)->envoyer();
        self::assertSame([1, 1], [$r['courriels'], $r['elements']], 'seul le nouvel élément est envoyé');
        Mail::assertSentCount(2);
    }

    public function test_envoi_niveau_minimal_adresses_et_preferences(): void
    {
        Mail::fake();
        $this->demandeAchat(['objet' => 'Achat normal']);
        $this->demandeAchat(['objet' => 'Achat urgent', 'urgence' => 'urgente']);
        $this->activerEmail($this->direction, 'direction@entreprise.mg', 3);
        $r = app(EnvoiNotifications039::class)->envoyer();
        self::assertSame([1, 1], [$r['courriels'], $r['elements']], 'niveau « urgent seulement »');

        $this->activerEmail($this->comptable, 'comptable@exemple.test');
        $this->activerEmail($this->juridique, 'juridique@exemple.invalid');
        self::assertSame(2, app(EnvoiNotifications039::class)->envoyer()['ignores'], 'les adresses de test ne reçoivent rien');
        DB::table('preferences_notifications_039')->where('user_id', $this->direction->id)->update(['email_actif' => 0, 'niveau_email' => 1]);
        $this->demandeAchat(['objet' => 'Troisième']);
        self::assertSame(0, app(EnvoiNotifications039::class)->envoyer()['courriels'], 'e-mail désactivé');
        $this->activerEmail($this->admin, 'groupe@entreprise.mg');
        self::assertSame(0, app(EnvoiNotifications039::class)->envoyer()['courriels'], 'accès groupe : aucun e-mail');
        Mail::assertSentCount(1);
    }

    public function test_un_echec_d_envoi_ne_marque_rien_et_n_arrete_personne(): void
    {
        config(['mail.default' => 'array']);
        app('mail.manager')->purge('array');
        $this->demandeAchat(['objet' => 'Achat à notifier']);
        $this->activerEmail($this->direction, 'direction@entreprise.mg');
        Event::listen(MessageSending::class, static function (): void {
            throw new \RuntimeException('serveur SMTP indisponible');
        });
        $r = app(EnvoiNotifications039::class)->envoyer();
        self::assertSame([0, 1], [$r['courriels'], $r['echecs']]);
        self::assertSame(0, DB::table('notifications_envoyees_039')->count(), 'rien n’est marqué envoyé après un échec');
        Event::forget(MessageSending::class);
        $r = app(EnvoiNotifications039::class)->envoyer();
        self::assertSame([1, 0], [$r['courriels'], $r['echecs']], 'nouvel essai réussi à l’exécution suivante');
        self::assertSame(1, DB::table('notifications_envoyees_039')->count());
    }

    public function test_un_message_contient_au_plus_vingt_elements(): void
    {
        Mail::fake();
        for ($i = 1; $i <= 25; $i++) {
            $this->demandeAchat(['objet' => 'Achat n° '.$i]);
        }
        $this->activerEmail($this->direction, 'direction@entreprise.mg');
        self::assertSame(20, app(EnvoiNotifications039::class)->envoyer()['elements']);
        self::assertSame(5, app(EnvoiNotifications039::class)->envoyer()['elements']);
        Mail::assertSentCount(2);
    }

    public function test_commande_et_planification(): void
    {
        Mail::fake();
        $this->artisan('fortitude:notifications-envoyer')->expectsOutputToContain('0 e-mail(s) envoyé(s)')->assertSuccessful();
        $commandes = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'fortitude:notifications-envoyer'));
        self::assertCount(1, $commandes);
        self::assertSame('* * * * *', $commandes->first()->expression);
    }
}
