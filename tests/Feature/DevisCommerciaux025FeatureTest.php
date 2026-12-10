<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Models\Client;
use App\Models\ContratClient;
use App\Models\DevisCommercial025;
use App\Models\Opportunite;
use App\Models\User;
use App\Services\DevisCommerciaux025;
use App\Services\MandatsService024;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\CompteurSocietes024;
use Tests\TestCase;

final class DevisCommerciaux025FeatureTest extends TestCase
{
    private int $a;
    private int $b;
    private int $p;
    private User $admin;
    private User $direction;
    private User $commercial;
    private User $comptable;
    private User $lecteurGroupe;
    private User $sansAcces;
    private User $directionB;
    private User $commercialB;
    private DevisCommerciaux025 $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $config = DB::connection()->getConfig();
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS utilisateur');
        if (config('app.env') !== 'testing' || ($config['driver'] ?? '') !== 'mysql'
            || ($config['database'] ?? '') !== 'fortitude_test'
            || ($config['username'] ?? '') !== 'fortitude_test_user'
            || (int) ($config['port'] ?? 0) !== 3307
            || $reel->nom !== 'fortitude_test'
            || ! str_starts_with((string) $reel->utilisateur, 'fortitude_test_user@')) {
            throw new \LogicException('ARRÊT : la suite 025 exige fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'prospects', 'opportunites', 'clients', 'contrats_clients',
            'devis_commerciaux_025', 'lignes_devis_commerciaux_025', 'catalogue_references_021', 'commerciaux'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        DB::beginTransaction();
        $ids = [];
        for ($i = 254; $i >= 201 && count($ids) < 3; $i--) {
            if (! DB::table('societes')->where('id', $i)->exists()) {
                DB::table('societes')->insert(['id' => $i, 'code' => 'T025'.$i, 'nom' => 'Société de test 025 '.$i, 'actif' => 1]);
                $ids[] = $i;
            }
        }
        if (count($ids) !== 3) {
            throw new \LogicException('Trois identifiants temporaires sont nécessaires pour 025.');
        }
        [$this->a, $this->b, $this->p] = $ids;
        $this->admin = $this->utilisateur('complet');
        $this->lecteurGroupe = $this->utilisateur('lecture');
        $this->sansAcces = $this->utilisateur('aucun');
        $this->direction = $this->membre('direction', $this->a);
        $this->commercial = $this->membre('commercial', $this->a);
        $this->comptable = $this->membre('comptable', $this->a);
        $this->directionB = $this->membre('direction', $this->b);
        $this->commercialB = $this->membre('commercial', $this->b);
        $this->svc = app(DevisCommerciaux025::class);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        CompteurSocietes024::restaurer();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- fixtures

    private function utilisateur(string $groupe = 'aucun', ?int $appartenance = null): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Compte de test 025', 'email' => 'test025'.bin2hex(random_bytes(7)).'@example.invalid',
            'password_hash' => password_hash('CompteDeTest025!', PASSWORD_BCRYPT, ['cost' => 4]),
            'acces_groupe' => $groupe, 'actif' => 1, 'societe_appartenance_id' => $appartenance,
        ]);
        $u = new User();
        $u->id = (int) $id;
        $u->actif = 1;
        $u->acces_groupe = $groupe;
        return $u;
    }

    private function membre(string $role, int $societe, ?int $appartenance = null): User
    {
        $u = $this->utilisateur('aucun', $appartenance);
        DB::table('user_societes')->insert(['user_id' => $u->id, 'societe_id' => $societe, 'role' => $role]);
        return $u;
    }

    private function connecter(User $u, int $societe): void
    {
        $this->actingAs($u);
        session()->put('societe_active_id', $societe);
    }

    private function client(int $societe, string $code = 'CLI1', string $nom = 'Client de test'): int
    {
        return (int) DB::table('clients')->insertGetId(['societe_id' => $societe, 'code' => $code, 'nom' => $nom]);
    }

    private function prospect(int $societe, string $nom = 'Prospect de test', ?int $clientId = null): int
    {
        return (int) DB::table('prospects')->insertGetId(['societe_id' => $societe, 'nom' => $nom,
            'telephone' => '0340000000', 'email' => 'p@example.invalid', 'client_id' => $clientId]);
    }

    private function opportunite(int $societe, int $prospect, string $etape = 'qualification', string $titre = 'Affaire de test'): int
    {
        return (int) DB::table('opportunites')->insertGetId(['societe_id' => $societe, 'prospect_id' => $prospect,
            'titre' => $titre, 'etape' => $etape]);
    }

    private function donnees(array $sur = []): array
    {
        return $sur + ['objet' => 'Télésurveillance du site principal', 'prospect_id' => null, 'client_id' => null,
            'date_devis' => now()->toDateString(), 'date_validite' => now()->addDays(30)->toDateString(),
            'conditions' => 'Paiement à 30 jours.'];
    }

    private function ligne(string $designation, string $frequence, string $qte, string $prix, string $remise = '0', string $tva = '0.2000'): array
    {
        return ['designation' => $designation, 'frequence' => $frequence, 'quantite' => $qte,
            'prix_unitaire_ht' => $prix, 'remise_pourcent' => $remise, 'tva_taux' => $tva];
    }

    /** @return list<array<string, mixed>> */
    private function lignesStandard(): array
    {
        return [$this->ligne('Installation', 'ponctuel', '2', '100000.00', '10'), $this->ligne('Télésurveillance', 'mensuel', '1', '30000.00')];
    }

    private function lignesRecurrentes(): array
    {
        return [$this->ligne('Installation', 'ponctuel', '1', '50000.00'), $this->ligne('Télésurveillance', 'mensuel', '1', '30000.00'),
            $this->ligne('Maintenance annuelle', 'annuel', '1', '120000.00')];
    }

    /** Devis créé par l'acteur courant, déjà envoyé et accepté. */
    private function devisAccepte(User $acteur, int $societe, array $donnees, array $lignes): DevisCommercial025
    {
        $this->connecter($acteur, $societe);
        $d = $this->svc->creer($acteur, $donnees, $lignes);
        $this->svc->envoyer($acteur, (int) $d->id);
        $this->svc->accepter($acteur, (int) $d->id, ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto']);
        return DevisCommercial025::query()->findOrFail($d->id);
    }

    private function refus(callable $action, string $cle, string $contexte = ''): void
    {
        try {
            $action();
            self::fail('Refus attendu : '.$contexte);
        } catch (ValidationException $e) {
            self::assertArrayHasKey($cle, $e->errors(), $contexte.' — erreurs : '.json_encode(array_keys($e->errors())));
        }
    }

    private function http(User $u, int $societe): static
    {
        return $this->actingAs($u)->withSession(['societe_active_id' => $societe, 'fortitude_mfa_user_id' => $u->id]);
    }

    // ---------------------------------------------------------------- création

    public function test_creation_numerotation_et_totaux_exacts(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d1 = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $annee = (int) date('Y');
        self::assertSame(sprintf('DEV-%d-0001', $annee), $d1->numero);
        self::assertSame('210000.00', $d1->fresh()->total_ht);
        self::assertSame('42000.00', $d1->fresh()->total_tva);
        self::assertSame('252000.00', $d1->fresh()->total_ttc);
        self::assertSame('brouillon', $d1->fresh()->statut);
        $lignes = $this->svc->lignes((int) $d1->id);
        self::assertSame([1, 2], array_map(static fn ($l) => (int) $l['ordre'], $lignes));
        self::assertSame(['180000.00', '30000.00'], array_map(static fn ($l) => $l['total_ht'], $lignes));
        self::assertSame(1, DB::table('audit_log')->where('societe_id', $this->a)->where('table_name', 'devis_commerciaux_025')
            ->where('row_id', $d1->id)->where('action', 'create')->count());

        $d2 = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        self::assertSame(sprintf('DEV-%d-0002', $annee), $d2->numero);
        $futur = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect, 'date_devis' => '2099-01-10', 'date_validite' => '2099-02-10']), $this->lignesStandard());
        self::assertSame('DEV-2099-0001', $futur->numero, 'séquence propre à chaque année');

        $prospectB = $this->prospect($this->b);
        $this->connecter($this->commercialB, $this->b);
        $dB = $this->svc->creer($this->commercialB, $this->donnees(['prospect_id' => $prospectB]), $this->lignesStandard());
        self::assertSame(sprintf('DEV-%d-0001', $annee), $dB->numero, 'séquence propre à chaque société');
    }

    public function test_validations_de_creation(): void
    {
        $prospect = $this->prospect($this->a);
        $prospectB = $this->prospect($this->b, 'Prospect de B');
        $clientB = $this->client($this->b, 'CLB1', 'Client de B');
        DB::table('catalogue_references_021')->insert(['societe_id' => $this->b, 'code' => 'REF-B', 'nom' => 'Réf B', 'nature' => 'service',
            'frequence' => 'mensuel', 'unite' => 'mois', 'prix_ht' => '1.00', 'tva_taux' => '0.2000', 'actif' => 1, 'created_by' => $this->admin->id]);
        $refB = (int) DB::table('catalogue_references_021')->where('code', 'REF-B')->value('id');
        DB::table('commerciaux')->insert(['societe_id' => $this->a, 'nom' => 'Inactif', 'actif' => 0]);
        $commercialInactif = (int) DB::table('commerciaux')->where('nom', 'Inactif')->value('id');
        $this->connecter($this->commercial, $this->a);
        $ok = $this->donnees(['prospect_id' => $prospect]);
        $l = $this->lignesStandard();
        $creer = fn (array $d, array $lignes) => fn () => $this->svc->creer($this->commercial, $d, $lignes);

        $this->refus($creer($this->donnees(), $l), 'client_id', 'aucun destinataire');
        $this->refus($creer($this->donnees(['prospect_id' => $prospectB]), $l), 'prospect_id', 'prospect d’une autre société');
        $this->refus($creer($this->donnees(['prospect_id' => $prospect, 'client_id' => $clientB]), $l), 'client_id', 'client d’une autre société');
        $this->refus($creer($ok + ['commercial_id' => $commercialInactif], $l), 'commercial_id', 'commercial inactif');
        $this->refus($creer(array_merge($ok, ['objet' => ' ']), $l), 'objet', 'objet vide');
        $this->refus($creer(array_merge($ok, ['date_devis' => '2026-02-31']), $l), 'date_devis', 'date invalide');
        $this->refus($creer(array_merge($ok, ['date_validite' => now()->subDay()->toDateString()]), $l), 'date_validite', 'validité avant le devis');
        $this->refus($creer($ok, []), 'lignes', 'aucune ligne');
        $this->refus($creer($ok, array_fill(0, 51, $l[0])), 'lignes', 'plus de 50 lignes');
        $this->refus($creer($ok, [array_merge($l[0], ['frequence' => 'hebdomadaire'])]), 'lignes.0.frequence', 'fréquence');
        $this->refus($creer($ok, [array_merge($l[0], ['quantite' => '0'])]), 'lignes.0.quantite', 'quantité nulle');
        $this->refus($creer($ok, [array_merge($l[0], ['prix_unitaire_ht' => '-1.00'])]), 'lignes.0.prix_unitaire_ht', 'prix négatif');
        $this->refus($creer($ok, [array_merge($l[0], ['remise_pourcent' => '100.01'])]), 'lignes.0.remise_pourcent', 'remise > 100');
        $this->refus($creer($ok, [array_merge($l[0], ['tva_taux' => '1.5000'])]), 'lignes.0.tva_pourcent', 'TVA > 100 %');
        $this->refus($creer($ok, [array_merge($l[0], ['designation' => ''])]), 'lignes.0.designation', 'désignation vide');
        $this->refus($creer($ok, [array_merge($l[0], ['catalogue_reference_id' => $refB])]), 'lignes.0.catalogue_reference_id', 'catalogue d’une autre société');
        $this->refus($creer($ok, [array_merge($l[0], ['prix_unitaire_ht' => '10.005'])]), 'lignes.0.quantite', 'trois décimales');
        self::assertSame(0, DevisCommercial025::query()->count(), 'aucun devis créé par les cas refusés');
        self::assertSame(0, DB::table('lignes_devis_commerciaux_025')->where('societe_id', $this->a)->count());
    }

    public function test_modification_uniquement_en_brouillon_et_totaux_recalcules(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->svc->modifier($this->commercial, (int) $d->id, $this->donnees(['prospect_id' => $prospect, 'objet' => 'Objet révisé']),
            [$this->ligne('Prestation unique', 'ponctuel', '1', '1000.00', '0', '0')]);
        $d->refresh();
        self::assertSame('Objet révisé', $d->objet);
        self::assertSame(['1000.00', '0.00', '1000.00'], [$d->total_ht, $d->total_tva, $d->total_ttc]);
        self::assertCount(1, $this->svc->lignes((int) $d->id));
        $this->svc->envoyer($this->commercial, (int) $d->id);
        $this->refus(fn () => $this->svc->modifier($this->commercial, (int) $d->id, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard()), 'devis', 'modification après envoi');
    }

    // ---------------------------------------------------------------- transitions

    public function test_envoi_regles_et_avancement_de_lopportunite(): void
    {
        $prospect = $this->prospect($this->a);
        $opp = $this->opportunite($this->a, $prospect, 'qualification');
        $oppAvancee = $this->opportunite($this->a, $prospect, 'negociation', 'Déjà en négociation');
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['opportunite_id' => $opp]), $this->lignesStandard());
        self::assertSame($prospect, (int) $d->prospect_id, 'le prospect vient de l’opportunité');
        $this->svc->envoyer($this->commercial, (int) $d->id);
        $d->refresh();
        self::assertSame(['envoye', now()->toDateString()], [$d->statut, $d->date_envoi]);
        self::assertSame('proposition', DB::table('opportunites')->where('id', $opp)->value('etape'));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'opportunites')->where('row_id', $opp)->where('action', 'update')->count());
        $this->refus(fn () => $this->svc->envoyer($this->commercial, (int) $d->id), 'devis', 'double envoi');

        $d2 = $this->svc->creer($this->commercial, $this->donnees(['opportunite_id' => $oppAvancee]), $this->lignesStandard());
        $this->svc->envoyer($this->commercial, (int) $d2->id);
        self::assertSame('negociation', DB::table('opportunites')->where('id', $oppAvancee)->value('etape'), 'jamais de retour en arrière');

        $zero = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), [$this->ligne('Offert', 'ponctuel', '1', '0.00')]);
        $this->refus(fn () => $this->svc->envoyer($this->commercial, (int) $zero->id), 'devis', 'total nul');
        $perime = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect,
            'date_devis' => now()->subDays(10)->toDateString(), 'date_validite' => now()->subDay()->toDateString()]), $this->lignesStandard());
        $this->refus(fn () => $this->svc->envoyer($this->commercial, (int) $perime->id), 'devis', 'validité dépassée');
    }

    public function test_acceptation_regles_de_date_et_effet_sur_lopportunite(): void
    {
        $prospect = $this->prospect($this->a);
        $opp = $this->opportunite($this->a, $prospect);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['opportunite_id' => $opp]), $this->lignesStandard());
        $accepter = fn (array $x) => fn () => $this->svc->accepter($this->commercial, (int) $d->id, $x + ['signataire_client' => 'M. Rakoto', 'date_decision' => now()->toDateString()]);
        $this->refus($accepter([]), 'devis', 'acceptation d’un brouillon');
        $this->svc->envoyer($this->commercial, (int) $d->id);
        $this->refus($accepter(['signataire_client' => '']), 'signataire_client', 'signataire manquant');
        $this->refus($accepter(['date_decision' => now()->addDay()->toDateString()]), 'date_decision', 'date future');
        $this->refus($accepter(['date_decision' => '2026-13-01']), 'date_decision', 'date invalide');
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update(['date_envoi' => now()->subDays(2)->toDateString()]);
        $this->refus($accepter(['date_decision' => now()->subDays(3)->toDateString()]), 'date_decision', 'avant l’envoi');
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update(['date_validite' => now()->subDay()->toDateString(), 'date_devis' => now()->subDays(5)->toDateString()]);
        $this->refus($accepter([]), 'date_decision', 'validité dépassée à la date d’acceptation');
        $this->svc->accepter($this->commercial, (int) $d->id, ['date_decision' => now()->subDay()->toDateString(),
            'signataire_client' => 'M. Rakoto', 'reference_bon_commande' => 'BC-77']);
        $d->refresh();
        self::assertSame(['accepte', 'M. Rakoto', 'BC-77'], [$d->statut, $d->signataire_client, $d->reference_bon_commande]);
        $o = DB::table('opportunites')->where('id', $opp)->first();
        self::assertSame(['gagne', 100], [$o->etape, (int) $o->probabilite]);
        self::assertSame('210000.00', $o->montant_estime_ht);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'devis_commerciaux_025')->where('row_id', $d->id)->where('action', 'update')->count() - 1);
    }

    public function test_refus_et_perte_de_lopportunite_sans_jamais_deprecier_une_affaire_gagnee(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $envoye = function (?int $opp) {
            $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $opp === null ? $this->prospect($this->a, 'P'.bin2hex(random_bytes(3))) : null, 'opportunite_id' => $opp]), $this->lignesStandard());
            $this->svc->envoyer($this->commercial, (int) $d->id);
            return (int) $d->id;
        };
        $o1 = $this->opportunite($this->a, $prospect, 'qualification', 'O1');
        $id1 = $envoye($o1);
        $this->refus(fn () => $this->svc->refuser($this->commercial, $id1, 'non', false), 'motif', 'motif trop court');
        $this->svc->refuser($this->commercial, $id1, 'Prix trop élevé', false);
        $d1 = DevisCommercial025::query()->find($id1);
        self::assertSame(['refuse', 'Prix trop élevé'], [$d1->statut, $d1->motif_decision]);
        self::assertSame('proposition', DB::table('opportunites')->where('id', $o1)->value('etape'), 'sans demande, l’opportunité reste ouverte');

        $o2 = $this->opportunite($this->a, $prospect, 'qualification', 'O2');
        $this->svc->refuser($this->commercial, $envoye($o2), 'Choix d’un concurrent', true);
        $o2l = DB::table('opportunites')->where('id', $o2)->first();
        self::assertSame(['perdu', 0], [$o2l->etape, (int) $o2l->probabilite]);

        $o3 = $this->opportunite($this->a, $prospect, 'gagne', 'O3');
        $this->svc->refuser($this->commercial, $envoye($o3), 'Doublon de devis', true);
        self::assertSame('gagne', DB::table('opportunites')->where('id', $o3)->value('etape'), 'une affaire gagnée n’est jamais perdue automatiquement');

        $brouillon = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->refus(fn () => $this->svc->refuser($this->commercial, (int) $brouillon->id, 'Motif suffisant', false), 'devis', 'refus d’un brouillon');
    }

    public function test_annulation_brouillon_ou_envoye_mais_jamais_accepte(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $b = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->refus(fn () => $this->svc->annuler($this->commercial, (int) $b->id, 'abc'), 'motif', 'motif trop court');
        $this->svc->annuler($this->commercial, (int) $b->id, 'Demande abandonnée');
        self::assertSame('annule', $b->fresh()->statut);
        $this->refus(fn () => $this->svc->annuler($this->commercial, (int) $b->id, 'Deuxième tentative'), 'devis', 'double annulation');

        $e = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->svc->envoyer($this->commercial, (int) $e->id);
        $this->svc->annuler($this->commercial, (int) $e->id, 'Erreur sur le périmètre');
        self::assertSame('annule', $e->fresh()->statut);

        $a = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->refus(fn () => $this->svc->annuler($this->commercial, (int) $a->id, 'Trop tard pour annuler'), 'devis', 'annulation d’un devis accepté');
    }

    public function test_expiration_deduite_filtres_et_indicateurs(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->svc->envoyer($this->commercial, (int) $d->id);
        self::assertSame(1, $this->svc->requete(['statut' => 'envoye'])->count());
        self::assertSame(0, $this->svc->requete(['statut' => 'expire'])->count());
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update([
            'date_devis' => now()->subDays(40)->toDateString(), 'date_envoi' => now()->subDays(39)->toDateString(),
            'date_validite' => now()->subDays(9)->toDateString(), 'annee' => (int) now()->subDays(40)->format('Y')]);
        self::assertSame('expire', DevisCommercial025::query()->find($d->id)->statutEffectif());
        self::assertSame(1, $this->svc->requete(['statut' => 'expire'])->count());
        self::assertSame(0, $this->svc->requete(['statut' => 'envoye'])->count());
        $annee = (int) now()->subDays(40)->format('Y');
        $s = $this->svc->synthese($annee);
        self::assertSame([1, 0, 1], [$s['expires'], $s['en_cours'], $s['envoyes']]);
        self::assertSame('0.0', $s['taux']);
        $this->refus(fn () => $this->svc->accepter($this->commercial, (int) $d->id, ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto']), 'date_decision', 'acceptation d’un devis expiré');
        $this->svc->refuser($this->commercial, (int) $d->id, 'Réponse tardive négative', false);
        self::assertSame('refuse', $d->fresh()->statut, 'un refus tardif reste enregistrable');
    }

    public function test_revision_copie_les_lignes_et_garde_la_filiation(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect, 'conditions' => 'Conditions d’origine']), $this->lignesStandard());
        $this->svc->envoyer($this->commercial, (int) $d->id);
        $this->svc->refuser($this->commercial, (int) $d->id, 'Remise demandée', false);
        $r = $this->svc->dupliquer($this->commercial, (int) $d->id);
        self::assertNotSame($d->numero, $r->numero);
        self::assertSame(['brouillon', 2, (int) $d->id], [$r->statut, (int) $r->revision, (int) $r->devis_parent_id]);
        self::assertSame(['210000.00', null, now()->toDateString(), now()->addDays(30)->toDateString(), 'Conditions d’origine'],
            [$r->total_ht, $r->contrat_id, $r->date_devis, $r->date_validite, $r->conditions]);
        self::assertSame(array_column($this->svc->lignes((int) $d->id), 'designation'), array_column($this->svc->lignes((int) $r->id), 'designation'));
        $r3 = $this->svc->dupliquer($this->commercial, (int) $r->id);
        self::assertSame(3, (int) $r3->revision);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'devis_commerciaux_025')->where('row_id', $r->id)->where('action', 'create')->count());
    }

    // ---------------------------------------------------------------- conversion en contrat

    public function test_conversion_cree_le_contrat_avec_le_montant_recurrent_exact(): void
    {
        $client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
        $prospect = $this->prospect($this->a, 'Hôtel Soleil', $client);
        $opp = $this->opportunite($this->a, $prospect);
        $d = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['opportunite_id' => $opp]), $this->lignesRecurrentes());
        self::assertSame($client, (int) $d->client_id, 'le client vient du prospect');

        $contrat = $this->svc->convertir($this->commercial, (int) $d->id, ['periodicite' => 'trimestriel',
            'date_debut' => now()->toDateString(), 'reference' => 'CTR-TEST-1']);
        $c = ContratClient::query()->findOrFail($contrat->id);
        self::assertSame(['brouillon', 'trimestriel', '120000.00', 'CTR-TEST-1', $client, $opp],
            [$c->statut, $c->periodicite, $c->montant_ht_previsionnel, $c->reference, (int) $c->client_id, (int) $c->opportunite_id]);
        self::assertStringContainsString($d->numero, (string) $c->notes);
        self::assertStringContainsString('50000.00', (string) $c->notes, 'les lignes ponctuelles sont rappelées');
        self::assertSame((int) $c->id, (int) $d->fresh()->contrat_id);
        self::assertSame('gagne', DB::table('opportunites')->where('id', $opp)->value('etape'));
        $this->refus(fn () => $this->svc->convertir($this->commercial, (int) $d->id, ['date_debut' => now()->toDateString()]), 'devis', 'double conversion');
        self::assertSame(1, ContratClient::query()->count());

        $d2 = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), [$this->ligne('Abonnement', 'mensuel', '1', '10000.00')]);
        $c2 = $this->svc->convertir($this->commercial, (int) $d2->id, ['date_debut' => now()->toDateString()]);
        self::assertSame('CTR-'.substr((string) $d2->numero, 4), $c2->reference, 'référence par défaut');
        self::assertSame(['mensuel', '10000.00'], [$c2->periodicite, $c2->montant_ht_previsionnel]);
    }

    public function test_conversion_refusee_dans_les_cas_incoherents(): void
    {
        $client = $this->client($this->a, 'CLI1');
        $clientB = $this->client($this->b, 'CLB1');
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $envoye = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $client]), $this->lignesRecurrentes());
        $this->refus(fn () => $this->svc->convertir($this->commercial, (int) $envoye->id, ['date_debut' => now()->toDateString()]), 'devis', 'devis non accepté');
        $this->svc->envoyer($this->commercial, (int) $envoye->id);
        $this->refus(fn () => $this->svc->convertir($this->commercial, (int) $envoye->id, ['date_debut' => now()->toDateString()]), 'devis', 'devis seulement envoyé');

        $ponctuel = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), [$this->ligne('Matériel', 'ponctuel', '1', '10000.00')]);
        $this->refus(fn () => $this->svc->convertir($this->commercial, (int) $ponctuel->id, ['date_debut' => now()->toDateString()]), 'devis', 'aucune ligne récurrente');

        $d = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospect]), $this->lignesRecurrentes());
        $conv = fn (array $o) => fn () => $this->svc->convertir($this->commercial, (int) $d->id, $o + ['date_debut' => now()->toDateString()]);
        $this->refus($conv(['periodicite' => 'hebdomadaire', 'client_id' => $client]), 'periodicite', 'périodicité inconnue');
        $this->refus($conv(['date_fin' => now()->subDay()->toDateString(), 'client_id' => $client]), 'date_fin', 'fin avant début');
        $this->refus($conv([]), 'client_id', 'aucun client ni création');
        $this->refus($conv(['client_id' => $clientB]), 'client_id', 'client d’une autre société');
        $this->refus($conv(['client_id' => $client, 'reference' => str_repeat('X', 61)]), 'reference', 'référence trop longue');
        $this->svc->convertir($this->commercial, (int) $d->id, ['date_debut' => now()->toDateString(), 'client_id' => $client, 'reference' => 'CTR-DOUBLON']);
        $d2 = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), $this->lignesRecurrentes());
        $this->refus(fn () => $this->svc->convertir($this->commercial, (int) $d2->id, ['date_debut' => now()->toDateString(), 'reference' => 'CTR-DOUBLON']), 'reference', 'référence déjà utilisée');
        self::assertNull($d2->fresh()->contrat_id, 'aucun effet partiel après un refus');
    }

    public function test_creation_du_client_a_la_conversion_est_reservee_a_la_direction(): void
    {
        $this->client($this->a, 'CLI1');
        $prospect = $this->prospect($this->a, 'Nouveau client SARL');
        $d = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospect]), $this->lignesRecurrentes());
        try {
            $this->svc->convertir($this->commercial, (int) $d->id, ['date_debut' => now()->toDateString(), 'creer_client' => true, 'client_code' => 'NVX1']);
            self::fail('403 attendu : seule la direction crée un client');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertSame(0, Client::query()->where('code', 'NVX1')->count());
        self::assertNull($d->fresh()->contrat_id);

        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->svc->convertir($this->direction, (int) $d->id, ['date_debut' => now()->toDateString(), 'creer_client' => true, 'client_code' => 'CLI1']), 'client_code', 'code client déjà pris');
        $this->refus(fn () => $this->svc->convertir($this->direction, (int) $d->id, ['date_debut' => now()->toDateString(), 'creer_client' => true, 'client_code' => '']), 'client_code', 'code client vide');
        $contrat = $this->svc->convertir($this->direction, (int) $d->id, ['date_debut' => now()->toDateString(), 'creer_client' => true, 'client_code' => 'NVX1']);
        $nouveau = Client::query()->where('code', 'NVX1')->firstOrFail();
        self::assertSame(['Nouveau client SARL', $nouveau->id], [$nouveau->nom, (int) $contrat->client_id]);
        self::assertSame((int) $nouveau->id, (int) DB::table('prospects')->where('id', $prospect)->value('client_id'));
        self::assertSame($this->a, (int) $nouveau->societe_id);
    }

    // ---------------------------------------------------------------- droits, isolation, mandats

    public function test_seuls_direction_commercial_et_groupe_complet_ecrivent(): void
    {
        $prospect = $this->prospect($this->a);
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->svc->creer($interdit, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->sansAcces, $this->a);
        try {
            $this->svc->creer($this->sansAcces, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
            self::fail('accès refusé attendu');
        } catch (HttpException|AuthorizationException $e) {
            self::addToAssertionCount(1);
        }
        foreach ([$this->direction, $this->commercial, $this->admin] as $autorise) {
            $this->connecter($autorise, $this->a);
            self::assertSame('brouillon', $this->svc->creer($autorise, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard())->statut);
        }
        // Même un acteur autorisé ne peut agir qu'au nom de l'utilisateur authentifié.
        $this->connecter($this->commercial, $this->a);
        try {
            $this->svc->creer($this->direction, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
            self::fail('403 attendu');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    public function test_isolation_stricte_entre_societes(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->connecter($this->directionB, $this->b);
        self::assertNull(DevisCommercial025::query()->find($d->id));
        self::assertSame(0, $this->svc->requete([])->count());
        self::assertSame([], $this->svc->lignes((int) $d->id));
        self::assertSame(0, $this->svc->synthese((int) date('Y'))['nombre']);
        foreach (['envoyer' => fn () => $this->svc->envoyer($this->directionB, (int) $d->id),
            'annuler' => fn () => $this->svc->annuler($this->directionB, (int) $d->id, 'Tentative inter-société'),
            'dupliquer' => fn () => $this->svc->dupliquer($this->directionB, (int) $d->id),
            'convertir' => fn () => $this->svc->convertir($this->directionB, (int) $d->id, ['date_debut' => now()->toDateString()])] as $nom => $action) {
            try {
                $action();
                self::fail('404 attendu : '.$nom);
            } catch (ModelNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('brouillon', DB::table('devis_commerciaux_025')->where('id', $d->id)->value('statut'));
    }

    public function test_collaborateur_prestataire_commercial_cree_mais_ne_convertit_pas(): void
    {
        $prospect = $this->prospect($this->a);
        $client = $this->client($this->a);
        $nexora = $this->membre('commercial', $this->p, $this->p);
        $aurion = $this->membre('comptable', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'commercial');
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'comptabilite');
        self::assertSame(['commercial'], DB::table('user_societes')->where('user_id', $nexora->id)->where('societe_id', $this->a)->pluck('role')->all());

        $d = $this->devisAccepte($nexora, $this->a, $this->donnees(['prospect_id' => $prospect, 'client_id' => $client]), $this->lignesRecurrentes());
        try {
            $this->svc->convertir($nexora, (int) $d->id, ['date_debut' => now()->toDateString()]);
            self::fail('403 attendu : le profil de service est en lecture seule sur les contrats');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertNull($d->fresh()->contrat_id);
        self::assertSame(0, ContratClient::query()->count());

        $this->http($nexora, $this->a)->get('/commercial/devis')->assertOk();
        $this->http($nexora, $this->a)->get('/commercial/devis/'.$d->id)->assertOk();
        $this->http($aurion, $this->a)->get('/commercial/devis')->assertForbidden();
        $this->http($aurion, $this->a)->get('/commercial/devis/'.$d->id)->assertForbidden();
    }

    // ---------------------------------------------------------------- HTTP de bout en bout

    public function test_cycle_complet_par_requetes_http(): void
    {
        $client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
        $prospect = $this->prospect($this->a, 'Hôtel Soleil', $client);
        $opp = $this->opportunite($this->a, $prospect, 'qualification', 'Surveillance hôtel');
        $lignes = [
            ['catalogue_reference_id' => '', 'designation' => 'Installation', 'frequence' => 'ponctuel', 'quantite' => '2', 'prix_unitaire_ht' => '100000.00', 'remise_pourcent' => '10', 'tva_pourcent' => '20'],
            ['catalogue_reference_id' => '', 'designation' => 'Télésurveillance', 'frequence' => 'mensuel', 'quantite' => '1', 'prix_unitaire_ht' => '30000', 'remise_pourcent' => '', 'tva_pourcent' => '20'],
            ['catalogue_reference_id' => '', 'designation' => '', 'frequence' => 'ponctuel', 'quantite' => '', 'prix_unitaire_ht' => '', 'remise_pourcent' => '', 'tva_pourcent' => ''],
        ];
        $corps = ['objet' => '<script>alert(1)</script>', 'opportunite_id' => $opp, 'date_devis' => now()->toDateString(),
            'date_validite' => now()->addDays(30)->toDateString(), 'conditions' => 'Paiement à 30 jours.', 'lignes' => $lignes];

        $this->http($this->commercial, $this->a)->get('/commercial/devis')->assertOk()->assertSee('Devis commerciaux');
        $this->http($this->commercial, $this->a)->get('/commercial/devis/nouveau?opportunite='.$opp)->assertOk()->assertSee('Surveillance hôtel');

        $mauvais = $corps;
        $mauvais['lignes'][0]['prix_unitaire_ht'] = '10.005';
        $this->http($this->commercial, $this->a)->post('/commercial/devis', $mauvais)->assertSessionHasErrors('lignes.0.prix_unitaire_ht');
        self::assertSame(0, DevisCommercial025::query()->count());

        $this->http($this->commercial, $this->a)->post('/commercial/devis', $corps)->assertRedirect();
        $d = DevisCommercial025::query()->firstOrFail();
        self::assertSame(['210000.00', 2], [$d->total_ht, count($this->svc->lignes((int) $d->id))], 'la ligne vide est ignorée, les totaux sont calculés côté serveur');
        $base = '/commercial/devis/'.$d->id;
        $page = $this->http($this->commercial, $this->a)->get($base)->assertOk();
        $page->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)->assertSee($d->numero);
        $this->http($this->commercial, $this->a)->get($base.'/modifier')->assertOk();
        $this->http($this->commercial, $this->a)->put($base, ['conditions' => 'Conditions révisées'] + $corps)->assertRedirect($base);
        self::assertSame('Conditions révisées', $d->fresh()->conditions);

        $this->http($this->commercial, $this->a)->post($base.'/envoyer')->assertRedirect($base);
        self::assertSame('envoye', $d->fresh()->statut);
        $this->http($this->commercial, $this->a)->get($base.'/modifier')->assertRedirect($base);
        $this->http($this->commercial, $this->a)->post($base.'/accepter', ['date_decision' => now()->toDateString(), 'signataire_client' => ''])->assertSessionHasErrors('signataire_client');
        self::assertSame('envoye', $d->fresh()->statut);
        $this->http($this->commercial, $this->a)->post($base.'/accepter', ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto'])->assertRedirect($base);
        self::assertSame('accepte', $d->fresh()->statut);
        $this->http($this->commercial, $this->a)->get($base)->assertSee('Convertir en contrat');

        $reponse = $this->http($this->commercial, $this->a)->post($base.'/convertir', ['periodicite' => 'mensuel', 'date_debut' => now()->toDateString()]);
        $contrat = ContratClient::query()->firstOrFail();
        $reponse->assertRedirect('/contrats/'.$contrat->id);
        self::assertSame(['30000.00', 'brouillon'], [$contrat->montant_ht_previsionnel, $contrat->statut]);

        $imprime = $this->http($this->commercial, $this->a)->get($base.'/imprimer')->assertOk();
        $imprime->assertSee('Bon pour accord', false)->assertSee('Accepté')->assertSee($d->numero)->assertSee('&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->http($this->commercial, $this->a)->get('/commercial/devis?q='.urlencode($d->numero))->assertOk()->assertSee($d->numero);
        $this->http($this->commercial, $this->a)->get('/commercial/opportunites/'.$opp)->assertOk()
            ->assertSee('commercial/devis/nouveau?opportunite='.$opp, false);
    }

    public function test_droits_et_isolation_par_requetes_http(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $base = '/commercial/devis/'.$d->id;
        $corps = ['objet' => 'X', 'prospect_id' => $prospect, 'date_devis' => now()->toDateString(),
            'date_validite' => now()->addDay()->toDateString(), 'lignes' => [['designation' => 'L', 'frequence' => 'ponctuel', 'quantite' => '1', 'prix_unitaire_ht' => '5', 'remise_pourcent' => '0', 'tva_pourcent' => '0']]];

        // Lecture autorisée à tout membre, écriture refusée au comptable.
        $this->http($this->comptable, $this->a)->get($base)->assertOk();
        $this->http($this->comptable, $this->a)->post('/commercial/devis', $corps)->assertForbidden();
        $this->http($this->comptable, $this->a)->post($base.'/envoyer')->assertForbidden();
        $this->http($this->comptable, $this->a)->post($base.'/annuler', ['motif' => 'Tentative sans droit'])->assertForbidden();
        // Compte groupe en lecture : consultation oui, écriture non (même chaîne que le reste de l'application).
        $this->http($this->lecteurGroupe, $this->a)->get($base)->assertOk();
        $this->http($this->lecteurGroupe, $this->a)->post('/commercial/devis', $corps)->assertForbidden();
        // Autre société : le devis n'existe pas.
        $this->http($this->directionB, $this->b)->get($base)->assertNotFound();
        $this->http($this->directionB, $this->b)->get($base.'/imprimer')->assertNotFound();
        $this->http($this->directionB, $this->b)->post($base.'/envoyer')->assertNotFound();
        self::assertSame('brouillon', DB::table('devis_commerciaux_025')->where('id', $d->id)->value('statut'));
        // Sans compte rattaché : refus.
        $this->http($this->sansAcces, $this->a)->get('/commercial/devis')->assertForbidden();
    }

    public function test_pipeline_groupe_consolide_et_reserve_au_groupe(): void
    {
        $envoyer = function (User $u, int $societe, string $nom, array $lignes, ?string $final = null) {
            $this->connecter($u, $societe);
            $p = $this->prospect($societe, $nom);
            $d = $this->svc->creer($u, $this->donnees(['prospect_id' => $p, 'date_devis' => '2097-03-01', 'date_validite' => '2097-12-31']), $lignes);
            if ($final !== 'brouillon') {
                $this->svc->envoyer($u, (int) $d->id);
            }
            if ($final === 'accepte') {
                $this->svc->accepter($u, (int) $d->id, ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto']);
            } elseif ($final === 'refuse') {
                $this->svc->refuser($u, (int) $d->id, 'Budget insuffisant', false);
            } elseif ($final === 'annule') {
                $this->svc->annuler($u, (int) $d->id, 'Demande retirée');
            }
            return $d;
        };
        $envoyer($this->commercial, $this->a, 'A1', $this->lignesRecurrentes(), 'accepte');
        $envoyer($this->commercial, $this->a, 'A2', $this->lignesStandard(), 'refuse');
        $envoyer($this->commercial, $this->a, 'A3', [$this->ligne('Gros matériel', 'ponctuel', '1', '100000.00', '0', '0')], null);
        $envoyer($this->commercial, $this->a, 'A4', $this->lignesStandard(), 'brouillon');
        $envoyer($this->commercial, $this->a, 'A5', $this->lignesStandard(), 'annule');
        $envoyer($this->commercialB, $this->b, 'B1', [$this->ligne('Abonnement', 'mensuel', '1', '10000.00')], 'accepte');

        $s = $this->svc->syntheseGroupe(2097);
        $lignes = array_column($s['lignes'], null, 'id');
        $a = $lignes[$this->a];
        self::assertSame([5, 3, 1, 1, 0, 1], [$a['nombre'], $a['envoyes'], $a['acceptes'], $a['refuses'], $a['expires'], $a['en_cours']]);
        self::assertSame(['100000.00', '200000.00', '40000.00', '50.0'], [$a['montant_en_cours'], $a['montant_signe'], $a['recurrent_mensuel_signe'], $a['taux']]);
        $b = $lignes[$this->b];
        self::assertSame([1, 1, '10000.00', '10000.00', '100.0'], [$b['acceptes'], $b['envoyes'], $b['montant_signe'], $b['recurrent_mensuel_signe'], $b['taux']]);
        self::assertSame([4, 2, 1], [$s['total']['envoyes'], $s['total']['acceptes'], $s['total']['refuses']]);
        self::assertSame(['210000.00', '50000.00', '66.7'], [$s['total']['montant_signe'], $s['total']['recurrent_mensuel_signe'], $s['total']['taux']]);
        self::assertSame(0, $this->svc->syntheseGroupe(2096)['total']['nombre']);

        $this->http($this->admin, $this->a)->get('/groupe/pipeline?annee=2097')->assertOk()->assertSee('Pipeline commercial du groupe');
        $this->http($this->lecteurGroupe, $this->a)->get('/groupe/pipeline')->assertOk();
        $this->http($this->commercial, $this->a)->get('/groupe/pipeline')->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/groupe/pipeline')->assertForbidden();
    }

    // ---------------------------------------------------------------- base de données

    public function test_contraintes_sql_protegent_les_donnees_meme_hors_application(): void
    {
        $prospect = $this->prospect($this->a);
        $base = ['societe_id' => $this->a, 'annee' => 2096, 'sequence' => 1, 'numero' => 'DEV-2096-0001', 'objet' => 'x',
            'prospect_id' => $prospect, 'date_devis' => '2096-01-10', 'date_validite' => '2096-02-10', 'created_at' => now(), 'updated_at' => now()];
        $inserer = static fn (array $l) => DB::table('devis_commerciaux_025')->insert($l);
        $inserer($base);
        $echecs = [
            'sans destinataire' => array_merge($base, ['numero' => 'DEV-2096-0002', 'sequence' => 2, 'prospect_id' => null]),
            'validité avant le devis' => array_merge($base, ['numero' => 'DEV-2096-0003', 'sequence' => 3, 'date_validite' => '2096-01-01']),
            'total négatif' => array_merge($base, ['numero' => 'DEV-2096-0004', 'sequence' => 4, 'total_ht' => '-1.00']),
            'numéro en double' => array_merge($base, ['sequence' => 9]),
            'séquence en double' => array_merge($base, ['numero' => 'DEV-2096-0009']),
        ];
        foreach ($echecs as $cas => $ligne) {
            try {
                $inserer($ligne);
                self::fail('Contrainte attendue : '.$cas);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
        $devisId = (int) DB::table('devis_commerciaux_025')->where('numero', 'DEV-2096-0001')->value('id');
        $ligne = ['societe_id' => $this->a, 'devis_id' => $devisId, 'ordre' => 1, 'designation' => 'L', 'frequence' => 'ponctuel',
            'quantite' => '1.00', 'prix_unitaire_ht' => '1.00', 'total_ht' => '1.00', 'total_tva' => '0.00'];
        DB::table('lignes_devis_commerciaux_025')->insert($ligne);
        foreach (['quantite' => '0.00', 'prix_unitaire_ht' => '-1.00', 'remise_pourcent' => '100.01', 'tva_taux' => '1.5000'] as $champ => $valeur) {
            try {
                DB::table('lignes_devis_commerciaux_025')->insert(array_merge($ligne, [$champ => $valeur, 'ordre' => 2]));
                self::fail('Contrainte attendue sur '.$champ);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
        $clientId = $this->client($this->a);
        DB::table('contrats_clients')->insert(['societe_id' => $this->a, 'client_id' => $clientId, 'reference' => 'CTR-U1', 'objet' => 'o',
            'date_debut' => '2096-01-01', 'periodicite' => 'mensuel', 'montant_ht_previsionnel' => '1.00']);
        $contratId = (int) DB::table('contrats_clients')->where('reference', 'CTR-U1')->value('id');
        DB::table('devis_commerciaux_025')->where('id', $devisId)->update(['contrat_id' => $contratId]);
        try {
            DB::table('devis_commerciaux_025')->insert(array_merge($base, ['numero' => 'DEV-2096-0010', 'sequence' => 10, 'contrat_id' => $contratId]));
            self::fail('Un contrat ne peut provenir que d’un seul devis');
        } catch (QueryException) {
            self::addToAssertionCount(1);
        }
    }

    public function test_routes_et_chaine_de_securite(): void
    {
        $attendues = ['commercial.devis.index' => 'GET', 'commercial.devis.create' => 'GET', 'commercial.devis.store' => 'POST',
            'commercial.devis.show' => 'GET', 'commercial.devis.edit' => 'GET', 'commercial.devis.update' => 'PUT',
            'commercial.devis.envoyer' => 'POST', 'commercial.devis.accepter' => 'POST', 'commercial.devis.refuser' => 'POST',
            'commercial.devis.annuler' => 'POST', 'commercial.devis.dupliquer' => 'POST', 'commercial.devis.convertir' => 'POST',
            'commercial.devis.imprimer' => 'GET', 'pipeline025.index' => 'GET'];
        foreach ($attendues as $nom => $methode) {
            $route = Route::getRoutes()->getByName($nom);
            self::assertNotNull($route, $nom);
            self::assertContains($methode, $route->methods(), $nom);
            $mw = $route->gatherMiddleware();
            self::assertContains('auth', $mw, $nom);
            self::assertContains(VerifierMfaFortitude::class, $mw, $nom);
            self::assertContains(LectureGroupeSeulement::class, $mw, $nom);
        }
        self::assertSame('commercial', \App\Support\ModulesSocietes022::moduleRoute('commercial.devis.convertir'), 'rattaché au module commercial (022)');
    }
}
