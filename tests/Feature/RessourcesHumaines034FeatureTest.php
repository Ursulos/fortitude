<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Agent030;
use App\Models\Conge034;
use App\Models\Salarie034;
use App\Services\AgentsGarde030;
use App\Services\CongesRh034;
use App\Services\IndicateursRh034;
use App\Services\MandatsService024;
use App\Services\SalariesRh034;
use App\Support\AccesMfa;
use App\Support\AccesRh034;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class RessourcesHumaines034FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private SalariesRh034 $salaries;
    private CongesRh034 $conges;
    private \App\Models\User $rh;
    private int $an;
    private CarbonImmutable $lundi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('034');
        $this->salaries = app(SalariesRh034::class);
        $this->conges = app(CongesRh034::class);
        $this->rh = $this->membre('juridique', $this->a);
        // Dates de test dans l'année suivante : toujours dans l'horizon de saisie et sans chevauchement d'année civile.
        $this->an = (int) now()->year + 1;
        $premier = CarbonImmutable::create($this->an, 1, 5)->startOfDay();
        $this->lundi = $premier->dayOfWeekIso === 1 ? $premier : $premier->next(CarbonImmutable::MONDAY);
        $this->connecter($this->direction, $this->a);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function salarie(array $sur = [], $acteur = null): Salarie034
    {
        $acteur ??= $this->direction;
        $this->connecter($acteur, $this->a);

        return $this->salaries->creer($acteur, $sur + ['matricule' => 'S-001', 'nom' => 'Rasoa', 'prenom' => 'Marie', 'fonction' => 'Assistante administrative', 'type_contrat' => 'cdi',
            'date_entree' => now()->subYears(2)->toDateString(), 'conges_annuels_jours' => 30]);
    }

    private function demande(Salarie034 $s, array $sur = [], $acteur = null): Conge034
    {
        $acteur ??= $this->rh;
        $this->connecter($acteur, $this->a);

        return $this->conges->demander($acteur, $sur + ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $this->lundi->format('Y-m-d'), 'fin' => $this->lundi->addDays(5)->format('Y-m-d')]);
    }

    // ---------------------------------------------------------------- droits

    public function test_matrice_des_droits_et_double_authentification(): void
    {
        $lecteur = $this->membre('lecteur', $this->a);
        $prestataire = $this->membre('juridique', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'juridique');
        self::assertTrue(DB::table('user_societes')->where('user_id', $prestataire->id)->where('societe_id', $this->a)->where('role', 'juridique')->whereNotNull('mandat_id')->exists(), 'précondition : accès dérivé créé');
        $attendu = ['direction' => [$this->direction, true, true, true], 'juridique (RH)' => [$this->rh, true, true, false], 'stock' => [$this->stock, false, false, false],
            'comptable' => [$this->comptable, false, false, false], 'lecteur' => [$lecteur, false, false, false], 'groupe lecture' => [$this->lecteurGroupe, false, false, false],
            'groupe complet' => [$this->admin, true, true, true], 'juridique par mandat' => [$prestataire, false, false, false]];
        foreach ($attendu as $nom => [$u, $voir, $gerer, $decider]) {
            $this->connecter($u, $this->a);
            self::assertSame([$voir, $gerer, $decider], [AccesRh034::voir($u), AccesRh034::gerer($u), AccesRh034::decider($u)], $nom);
        }
        $this->connecter($this->directionB, $this->a);
        self::assertFalse(AccesRh034::voir($this->directionB), 'direction d’une autre société');
        self::assertFalse(AccesRh034::voir(null));
        self::assertTrue(AccesMfa::requis($this->rh), 'le rôle juridique exige désormais la double authentification');
        self::assertFalse(AccesMfa::requis($lecteur));
    }

    public function test_les_services_refusent_les_roles_sans_droit(): void
    {
        $s = $this->salarie();
        foreach ([$this->stock, $this->comptable, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus, $this->a);
            foreach ([fn () => $this->salaries->creer($intrus, ['matricule' => 'X']), fn () => $this->conges->demander($intrus, ['salarie_id' => $s->id]),
                fn () => $this->conges->annuler($intrus, 1, 'motif')] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        $c = $this->demande($s);
        $this->connecter($this->rh, $this->a);
        try {
            $this->conges->decider($this->rh, $c->id, 'approuve', null);
            self::fail('403 attendu : seule la direction décide');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    // ---------------------------------------------------------------- dossiers

    public function test_creation_du_dossier_et_audit(): void
    {
        $s = $this->salarie(['matricule' => ' S-100 ', 'email' => 'Marie.Rasoa@Exemple.MG', 'telephone' => '+261 34 00 000 00'], $this->rh);
        self::assertSame(['S-100', 'marie.rasoa@exemple.mg', 'actif', $this->a], [$s->matricule, $s->email, $s->statut, (int) $s->societe_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'salaries_034')->where('row_id', $s->id)->where('action', 'create')->count());
    }

    public function test_validations_du_dossier(): void
    {
        $this->salarie();
        $c = fn (array $sur) => fn () => $this->salaries->creer($this->direction, $sur + ['matricule' => 'S-002', 'nom' => 'Rabe', 'prenom' => 'Paul', 'fonction' => 'Chauffeur', 'type_contrat' => 'cdi',
            'date_entree' => now()->toDateString()]);
        $this->refus($c(['matricule' => 'S-001']), 'matricule', 'doublon');
        $this->refus($c(['matricule' => '']), 'matricule', 'matricule vide');
        $this->refus($c(['nom' => '']), 'nom', 'nom vide');
        $this->refus($c(['fonction' => str_repeat('a', 151)]), 'fonction', 'fonction trop longue');
        $this->refus($c(['type_contrat' => 'cdx']), 'type_contrat', 'type inconnu');
        $this->refus($c(['date_entree' => '']), 'date_entree', 'entrée obligatoire');
        $this->refus($c(['date_entree' => '2026-02-30']), 'date_entree', 'date inexistante');
        $this->refus($c(['date_entree' => now()->addYears(2)->toDateString()]), 'date_entree', 'entrée trop lointaine');
        $this->refus($c(['type_contrat' => 'cdi', 'date_fin_contrat' => now()->addYear()->toDateString()]), 'date_fin_contrat', 'CDI sans fin');
        $this->refus($c(['type_contrat' => 'cdd']), 'date_fin_contrat', 'CDD sans fin');
        $this->refus($c(['type_contrat' => 'cdd', 'date_fin_contrat' => now()->subDay()->toDateString(), 'date_entree' => now()->toDateString()]), 'date_fin_contrat', 'fin avant entrée');
        $this->refus($c(['telephone' => 'abc']), 'telephone', 'téléphone invalide');
        $this->refus($c(['email' => 'pas-un-email']), 'email', 'e-mail invalide');
        $this->refus($c(['conges_annuels_jours' => '61']), 'conges_annuels_jours', 'droit trop élevé');
        $this->refus($c(['user_id' => 999999999]), 'user_id', 'compte inconnu');
        $this->refus($c(['agent_id' => 999999999]), 'agent_id', 'agent inconnu');
        $this->refus($c(['observations' => str_repeat('a', 501)]), 'observations', 'observations trop longues');
    }

    public function test_liens_avec_comptes_et_agents(): void
    {
        $agent = app(AgentsGarde030::class)->creer($this->direction, ['matricule' => 'AG-34', 'nom' => 'Rakoto', 'prenom' => 'Jean', 'date_entree' => '2025-01-01']);
        $s = $this->salarie(['agent_id' => $agent->id, 'user_id' => $this->stock->id]);
        self::assertSame([$agent->id, $this->stock->id], [(int) $s->agent_id, (int) $s->user_id]);
        $this->refus(fn () => $this->salaries->creer($this->direction, ['matricule' => 'S-3', 'nom' => 'A', 'prenom' => 'B', 'fonction' => 'C', 'type_contrat' => 'cdi', 'date_entree' => now()->toDateString(), 'agent_id' => $agent->id]), 'agent_id', 'agent déjà lié');
        $this->refus(fn () => $this->salaries->creer($this->direction, ['matricule' => 'S-4', 'nom' => 'A', 'prenom' => 'B', 'fonction' => 'C', 'type_contrat' => 'cdi', 'date_entree' => now()->toDateString(), 'user_id' => $this->stock->id]), 'user_id', 'compte déjà lié');
        $this->refus(fn () => $this->salaries->creer($this->direction, ['matricule' => 'S-5', 'nom' => 'A', 'prenom' => 'B', 'fonction' => 'C', 'type_contrat' => 'cdi', 'date_entree' => now()->toDateString(), 'user_id' => $this->directionB->id]), 'user_id', 'compte d’une autre société');
        $maj = $this->salaries->modifier($this->direction, $s->id, ['matricule' => 'S-001', 'nom' => 'Rasoa', 'prenom' => 'Marie', 'fonction' => 'Responsable RH', 'type_contrat' => 'cdi',
            'date_entree' => (string) $s->date_entree, 'agent_id' => $agent->id, 'user_id' => $this->stock->id, 'conges_annuels_jours' => 30]);
        self::assertSame('Responsable RH', $maj->fonction);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'salaries_034')->where('row_id', $s->id)->where('action', 'update')->count());
    }

    public function test_isolation_entre_societes(): void
    {
        $this->salarie();
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, Salarie034::query()->count());
        $b = $this->salaries->creer($this->directionB, ['matricule' => 'S-001', 'nom' => 'Autre', 'prenom' => 'Soc', 'fonction' => 'Gardien', 'type_contrat' => 'cdi', 'date_entree' => now()->toDateString()]);
        self::assertSame($this->b, (int) $b->societe_id);
        $this->connecter($this->direction, $this->a);
        self::assertSame(1, Salarie034::query()->count());
        $this->refus(fn () => $this->conges->demander($this->direction, ['salarie_id' => $b->id, 'type' => 'annuel', 'debut' => $this->lundi->format('Y-m-d'), 'fin' => $this->lundi->format('Y-m-d')]), 'salarie_id', 'salarié d’une autre société');
    }

    public function test_sortie_du_salarie(): void
    {
        $s = $this->salarie();
        $c = $this->demande($s);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->salaries->changerStatut($this->direction, $s->id, 'sorti'), 'statut', 'congé à venir');
        $this->conges->annuler($this->direction, $c->id, 'Départ de l’entreprise');
        $this->refus(fn () => $this->salaries->changerStatut($this->direction, $s->id, 'sorti', now()->subYears(5)->toDateString()), 'date_sortie', 'sortie avant entrée');
        $this->salaries->changerStatut($this->direction, $s->id, 'sorti', now()->toDateString());
        $f = Salarie034::query()->findOrFail($s->id);
        self::assertSame(['sorti', now()->toDateString()], [$f->statut, (string) $f->date_sortie]);
        $this->refus(fn () => $this->salaries->changerStatut($this->direction, $s->id, 'sorti'), 'statut', 'déjà sorti');
        $this->refus(fn () => $this->conges->demander($this->direction, ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $this->lundi->format('Y-m-d'), 'fin' => $this->lundi->format('Y-m-d')]), 'salarie_id', 'salarié sorti');
        $this->salaries->changerStatut($this->direction, $s->id, 'actif');
        self::assertNull(Salarie034::query()->findOrFail($s->id)->date_sortie);
    }

    // ---------------------------------------------------------------- congés

    public function test_comptage_des_jours_ouvrables_et_saisie_de_la_duree(): void
    {
        $s = $this->salarie();
        self::assertSame(6, $this->conges->joursOuvrables($this->lundi, $this->lundi->addDays(6)));
        self::assertSame(1, $this->conges->joursOuvrables($this->lundi->addDays(5), $this->lundi->addDays(6)));
        $c = $this->demande($s);
        self::assertSame(['demande', '6.0'], [$c->statut, (string) $c->jours]);

        $c2 = $this->demande($s, ['debut' => $this->lundi->addDays(7)->format('Y-m-d'), 'fin' => $this->lundi->addDays(12)->format('Y-m-d'), 'jours' => '5,5']);
        self::assertSame('5.5', (string) $c2->jours);
        $dim = $this->lundi->addDays(20);
        $this->refus(fn () => $this->conges->demander($this->rh, ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $dim->format('Y-m-d'), 'fin' => $dim->format('Y-m-d')]), 'debut', 'dimanche seul');
        $mardi = $this->lundi->addDays(15);
        foreach (['0', '0,3', '7', 'abc', '-1'] as $mauvais) {
            $this->refus(fn () => $this->conges->demander($this->rh, ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $mardi->format('Y-m-d'), 'fin' => $mardi->addDays(2)->format('Y-m-d'), 'jours' => $mauvais]), 'jours', 'jours '.$mauvais);
        }
    }

    public function test_droit_annuel_au_prorata(): void
    {
        $this->connecter($this->direction, $this->a);
        $s = $this->salarie(['date_entree' => $this->an.'-07-01']);
        self::assertSame(15.0, $this->conges->droitAnnuel($s, $this->an));
        self::assertSame(0.0, $this->conges->droitAnnuel($s, $this->an - 1));
        self::assertSame(30.0, $this->conges->droitAnnuel($s, $this->an + 1));
        $plein = $this->salarie(['matricule' => 'S-PLEIN', 'date_entree' => ($this->an - 3).'-03-10', 'conges_annuels_jours' => 24]);
        self::assertSame(24.0, $this->conges->droitAnnuel($plein, $this->an));
        $this->conges->droitAnnuel($plein, $this->an);
        $this->salaries->changerStatut($this->direction, $plein->id, 'sorti', $this->an.'-06-30');
        $sorti = Salarie034::query()->findOrFail($plein->id);
        self::assertSame(floor(24 * 181 / 365 * 2) / 2, $this->conges->droitAnnuel($sorti, $this->an));
    }

    public function test_solde_et_refus_si_insuffisant(): void
    {
        $s = $this->salarie(['conges_annuels_jours' => 10]);
        $this->demande($s, ['jours' => '6']);
        $solde = $this->conges->solde($s, $this->an);
        self::assertSame([10.0, 0.0, 6.0, 4.0], [$solde['droit'], $solde['pris'], $solde['en_attente'], $solde['disponible']]);
        $debut = $this->lundi->addDays(14);
        $this->refus(fn () => $this->conges->demander($this->rh, ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $debut->format('Y-m-d'), 'fin' => $debut->addDays(4)->format('Y-m-d'), 'jours' => '5']), 'jours', 'solde insuffisant');
        $maladie = $this->conges->demander($this->rh, ['salarie_id' => $s->id, 'type' => 'maladie', 'debut' => $debut->format('Y-m-d'), 'fin' => $debut->addDays(4)->format('Y-m-d')]);
        self::assertSame('maladie', $maladie->type);
        self::assertSame(4.0, $this->conges->solde($s, $this->an)['disponible']);
    }

    public function test_regles_de_la_demande(): void
    {
        $s = $this->salarie();
        $this->demande($s);
        $c = fn (array $sur) => fn () => $this->conges->demander($this->rh, $sur + ['salarie_id' => $s->id, 'type' => 'permission', 'debut' => $this->lundi->addDays(30)->format('Y-m-d'), 'fin' => $this->lundi->addDays(31)->format('Y-m-d')]);
        $this->connecter($this->rh, $this->a);
        $this->refus($c(['type' => 'vacances']), 'type', 'type inconnu');
        $this->refus($c(['debut' => 'demain']), 'debut', 'date invalide');
        $this->refus($c(['fin' => $this->lundi->addDays(29)->format('Y-m-d')]), 'fin', 'fin avant début');
        $this->refus($c(['debut' => ($this->an - 1).'-12-30', 'fin' => $this->an.'-01-02']), 'fin', 'deux années civiles');
        $this->refus($c(['debut' => now()->subDays(120)->format('Y-m-d'), 'fin' => now()->subDays(119)->format('Y-m-d')]), 'debut', 'trop ancien');
        $this->refus($c(['debut' => now()->addDays(500)->format('Y-m-d'), 'fin' => now()->addDays(501)->format('Y-m-d')]), 'fin', 'trop lointain');
        $this->refus($c(['debut' => $this->an.'-01-02', 'fin' => $this->an.'-09-30']), 'fin', 'durée excessive');
        $this->refus($c(['debut' => $this->lundi->addDays(2)->format('Y-m-d'), 'fin' => $this->lundi->addDays(8)->format('Y-m-d')]), 'debut', 'chevauchement');
        $this->refus($c(['motif' => str_repeat('a', 301)]), 'motif', 'motif trop long');
        $this->refus($c(['salarie_id' => 999999999]), 'salarie_id', 'salarié inconnu');
        $recent = $this->salarie(['matricule' => 'S-NEW', 'date_entree' => $this->lundi->addDays(20)->format('Y-m-d')]);
        $this->connecter($this->rh, $this->a);
        $this->refus($c(['salarie_id' => $recent->id, 'debut' => $this->lundi->addDays(10)->format('Y-m-d'), 'fin' => $this->lundi->addDays(11)->format('Y-m-d')]), 'debut', 'avant l’entrée du salarié');
        $suivant = $this->conges->demander($this->rh, ['salarie_id' => $s->id, 'type' => 'permission', 'debut' => $this->lundi->addDays(6)->format('Y-m-d'), 'fin' => $this->lundi->addDays(8)->format('Y-m-d')]);
        self::assertSame('demande', $suivant->statut);
    }

    public function test_decision_approbation_refus_et_annulation(): void
    {
        $s = $this->salarie(['conges_annuels_jours' => 10]);
        $a = $this->demande($s, ['jours' => '6']);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->conges->decider($this->direction, $a->id, 'peut-etre', null), 'decision', 'décision inconnue');
        $ok = $this->conges->decider($this->direction, $a->id, 'approuve', null);
        self::assertSame(['approuve', $this->direction->id], [$ok->statut, (int) $ok->decide_par]);
        self::assertNotNull($ok->decide_le);
        self::assertSame([6.0, 0.0], [$this->conges->solde($s, $this->an)['pris'], $this->conges->solde($s, $this->an)['en_attente']]);
        $this->refus(fn () => $this->conges->decider($this->direction, $a->id, 'refuse', 'Trop tard'), 'statut', 'déjà traitée');

        $b = $this->demande($s, ['debut' => $this->lundi->addDays(14)->format('Y-m-d'), 'fin' => $this->lundi->addDays(16)->format('Y-m-d'), 'type' => 'permission']);
        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->conges->decider($this->direction, $b->id, 'refuse', ' '), 'motif_decision', 'refus sans motif');
        $r = $this->conges->decider($this->direction, $b->id, 'refuse', 'Période de forte activité');
        self::assertSame(['refuse', 'Période de forte activité'], [$r->statut, $r->motif_decision]);

        $this->connecter($this->rh, $this->a);
        $this->refus(fn () => $this->conges->annuler($this->rh, $a->id, ''), 'motif_annulation', 'motif obligatoire');
        $an = $this->conges->annuler($this->rh, $a->id, 'Report à la demande du salarié');
        self::assertSame('annule', $an->statut);
        self::assertSame(0.0, $this->conges->solde($s, $this->an)['pris']);
        $this->refus(fn () => $this->conges->annuler($this->rh, $a->id, 'encore'), 'statut', 'déjà annulé');

        $commence = Conge034::query()->create(['salarie_id' => $s->id, 'type' => 'permission', 'debut' => now()->subDay()->toDateString(), 'fin' => now()->addDay()->toDateString(), 'jours' => 3,
            'statut' => 'approuve', 'decide_par' => $this->direction->id, 'decide_le' => now()]);
        $this->refus(fn () => $this->conges->annuler($this->rh, $commence->id, 'Trop tard pour annuler'), 'statut', 'congé déjà commencé');
        self::assertSame(3, DB::table('audit_log')->where('table_name', 'conges_034')->where('row_id', $a->id)->count());
    }

    public function test_une_approbation_reverifie_solde_et_chevauchement(): void
    {
        $s = $this->salarie(['conges_annuels_jours' => 10]);
        $a = $this->demande($s, ['jours' => '6']);
        $this->connecter($this->direction, $this->a);
        // Le droit baisse après la demande : l'approbation doit refuser.
        $this->salaries->modifier($this->direction, $s->id, ['matricule' => 'S-001', 'nom' => 'Rasoa', 'prenom' => 'Marie', 'fonction' => 'Assistante', 'type_contrat' => 'cdi',
            'date_entree' => (string) $s->date_entree, 'conges_annuels_jours' => 4]);
        $this->refus(fn () => $this->conges->decider($this->direction, $a->id, 'approuve', null), 'statut', 'solde devenu insuffisant');
        self::assertSame('demande', Conge034::query()->findOrFail($a->id)->statut);
    }

    // ---------------------------------------------------------------- indicateurs et écrans

    public function test_indicateurs(): void
    {
        $s1 = $this->salarie();
        $s2 = $this->salarie(['matricule' => 'S-002', 'type_contrat' => 'cdd', 'date_fin_contrat' => now()->addDays(10)->toDateString(), 'date_entree' => now()->subMonth()->toDateString()]);
        $this->salarie(['matricule' => 'S-003', 'type_contrat' => 'stage', 'date_fin_contrat' => now()->subDays(2)->toDateString(), 'date_entree' => now()->subMonths(3)->toDateString()]);
        $this->salarie(['matricule' => 'S-004', 'type_contrat' => 'cdd', 'date_fin_contrat' => now()->addMonths(6)->toDateString(), 'date_entree' => now()->subMonth()->toDateString()]);
        Conge034::query()->create(['salarie_id' => $s1->id, 'type' => 'permission', 'debut' => now()->subDay()->toDateString(), 'fin' => now()->addDay()->toDateString(), 'jours' => 3,
            'statut' => 'approuve', 'decide_par' => $this->direction->id, 'decide_le' => now()]);
        $this->demande($s2, ['type' => 'permission']);
        $this->connecter($this->direction, $this->a);
        $i = app(IndicateursRh034::class)->lire();
        self::assertSame([4, 1, 1, 2], [$i['effectif'], $i['en_conge'], $i['demandes_attente'], $i['echeances']]);
        self::assertSame(['cdi' => 1, 'cdd' => 2, 'stage' => 1], $i['par_contrat']);
    }

    public function test_ecrans_et_droits_http(): void
    {
        $s = $this->salarie();
        $c = $this->demande($s);
        foreach (['/rh', '/rh/salaries', '/rh/salaries/nouveau', "/rh/salaries/{$s->id}/modifier", '/rh/conges'] as $url) {
            $this->http($this->direction, $this->a)->get($url)->assertOk();
            $this->http($this->rh, $this->a)->get($url)->assertOk();
            $this->http($this->admin, $this->a)->get($url)->assertOk();
            foreach ([$this->stock, $this->comptable, $this->lecteurGroupe] as $intrus) {
                $this->http($intrus, $this->a)->get($url)->assertForbidden();
            }
        }
        $this->http($this->direction, $this->a)->get('/rh/salaries')->assertSee('Rasoa')->assertSee('Nouveau dossier');
        $this->http($this->direction, $this->a)->get('/rh/conges')->assertSee('Approuver')->assertSee('Refuser');
        $this->http($this->rh, $this->a)->get('/rh/conges')->assertDontSee('Approuver');
        $this->http($this->direction, $this->a)->get('/rh')->assertSee('Effectif actif')->assertSee('Contrats arrivant à échéance');
        $this->http($this->direction, $this->a)->get('/')->assertSee('Ressources humaines');
        $this->http($this->stock, $this->a)->get('/')->assertDontSee('Dossiers du personnel');
    }

    public function test_formulaires_http(): void
    {
        $donnees = ['matricule' => 'S-900', 'nom' => 'Rabe', 'prenom' => 'Paul', 'fonction' => 'Chauffeur', 'type_contrat' => 'cdd', 'date_entree' => now()->toDateString(),
            'date_fin_contrat' => now()->addMonths(6)->toDateString(), 'conges_annuels_jours' => 30];
        $this->http($this->stock, $this->a)->post('/rh/salaries', $donnees)->assertForbidden();
        $this->http($this->rh, $this->a)->post('/rh/salaries', $donnees)->assertRedirect(route('rh.salaries'));
        $s = Salarie034::query()->where('matricule', 'S-900')->firstOrFail();
        $this->http($this->rh, $this->a)->post('/rh/salaries', ['matricule' => 'S-900'] + $donnees)->assertSessionHasErrors('matricule');
        $this->http($this->rh, $this->a)->put("/rh/salaries/{$s->id}", ['fonction' => 'Chauffeur-livreur'] + $donnees)->assertRedirect(route('rh.salaries'));
        self::assertSame('Chauffeur-livreur', Salarie034::query()->findOrFail($s->id)->fonction);

        $debut = $this->lundi->format('Y-m-d');
        $this->http($this->rh, $this->a)->post('/rh/conges', ['salarie_id' => $s->id, 'type' => 'annuel', 'debut' => $debut, 'fin' => $this->lundi->addDays(2)->format('Y-m-d')])->assertRedirect(route('rh.conges'));
        $conge = Conge034::query()->firstOrFail();
        $this->http($this->rh, $this->a)->post("/rh/conges/{$conge->id}/decision", ['decision' => 'approuve'])->assertForbidden();
        $this->http($this->direction, $this->a)->post("/rh/conges/{$conge->id}/decision", ['decision' => 'refuse'])->assertSessionHasErrors('motif_decision');
        $this->http($this->direction, $this->a)->post("/rh/conges/{$conge->id}/decision", ['decision' => 'approuve'])->assertRedirect(route('rh.conges'));
        self::assertSame('approuve', Conge034::query()->findOrFail($conge->id)->statut);
        $this->http($this->rh, $this->a)->post("/rh/conges/{$conge->id}/annuler", ['motif_annulation' => 'Changement de planning'])->assertRedirect(route('rh.conges'));
        self::assertSame('annule', Conge034::query()->findOrFail($conge->id)->statut);
        $this->http($this->rh, $this->a)->post("/rh/salaries/{$s->id}/statut", ['statut' => 'suspendu'])->assertRedirect(route('rh.salaries'));
        self::assertSame('suspendu', Salarie034::query()->findOrFail($s->id)->statut);
    }
}
