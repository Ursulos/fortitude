<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Requests\CreerRefacturationInterne023Request;
use App\Models\User;
use App\Services\CompteResultat021H;
use App\Services\RefacturationInterne023;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class RefacturationInterne023FeatureTest extends TestCase
{
    private const ANNEE = 2098; // année isolée : aucune autre donnée de test ne s'y trouve.

    private int $a;
    private int $b;
    private User $admin;
    private User $lecteur;
    private User $local;
    private RefacturationInterne023 $service;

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
            throw new \LogicException('ARRÊT : la suite 023 exige fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes', 'users', 'audit_log', 'ecritures_resultat_021h', 'refacturations_internes_023'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        DB::beginTransaction();
        $ids = [];
        for ($i = 254; $i >= 201 && count($ids) < 2; $i--) {
            if (! DB::table('societes')->where('id', $i)->exists()) {
                DB::table('societes')->insert(['id' => $i, 'code' => 'T023'.$i, 'nom' => 'Société de test 023 '.$i, 'actif' => 1]);
                $ids[] = $i;
            }
        }
        if (count($ids) !== 2) {
            throw new \LogicException('Deux identifiants temporaires sont nécessaires pour 023.');
        }
        [$this->a, $this->b] = $ids;
        $this->admin = $this->utilisateur('complet');
        $this->lecteur = $this->utilisateur('lecture');
        $this->local = $this->utilisateur('aucun');
        $this->service = app(RefacturationInterne023::class);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        \Tests\Concerns\CompteurSocietes024::restaurer();
        parent::tearDown();
    }

    private function utilisateur(string $groupe): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Compte de test 023', 'email' => 'test023'.bin2hex(random_bytes(7)).'@example.invalid',
            'password_hash' => password_hash('CompteDeTest023!', PASSWORD_ARGON2ID),
            'acces_groupe' => $groupe, 'actif' => 1,
        ]);
        $u = new User();
        $u->id = (int) $id;
        $u->actif = 1;
        $u->acces_groupe = $groupe;
        return $u;
    }

    private function donnees(int $de, int $vers, string $montant, string $date = self::ANNEE.'-03-15'): array
    {
        return ['societe_emettrice_id' => $de, 'societe_beneficiaire_id' => $vers,
            'date_refacturation' => $date, 'categorie' => 'comptabilite',
            'libelle' => 'Tenue comptable mars', 'montant' => $montant];
    }

    private function ligne(array $synthese, int $societe): array
    {
        foreach ($synthese['lignes'] as $l) {
            if ($l['id'] === $societe) {
                return $l;
            }
        }
        self::fail('Société absente de la synthèse : '.$societe);
    }

    public function test_creation_genere_reference_et_audit_dans_les_deux_societes(): void
    {
        $id = $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '150000.50'));
        $ligne = DB::table('refacturations_internes_023')->where('id', $id)->first();
        self::assertSame(sprintf('RI-%d-%05d', self::ANNEE, $id), $ligne->reference);
        self::assertSame('150000.50', $ligne->montant);
        self::assertSame('active', $ligne->statut);
        foreach ([$this->a, $this->b] as $societe) {
            self::assertSame(1, DB::table('audit_log')->where('societe_id', $societe)
                ->where('table_name', 'refacturations_internes_023')->where('row_id', $id)
                ->where('action', 'create')->count());
        }
    }

    public function test_refus_des_donnees_incoherentes(): void
    {
        $cas = [
            'même société' => [$this->donnees($this->a, $this->a, '10.00'), 'societe_beneficiaire_id'],
            'montant nul' => [$this->donnees($this->a, $this->b, '0.00'), 'montant'],
            'montant négatif' => [$this->donnees($this->a, $this->b, '-5.00'), 'montant'],
            'trois décimales' => [$this->donnees($this->a, $this->b, '10.005'), 'montant'],
            'date invalide' => [$this->donnees($this->a, $this->b, '10.00', self::ANNEE.'-02-31'), 'date_refacturation'],
            'société inconnue' => [$this->donnees($this->a, 253 === $this->b || 253 === $this->a ? 252 : 253, '10.00'), 'societe_emettrice_id'],
        ];
        $cas['catégorie inconnue'] = [array_merge($this->donnees($this->a, $this->b, '10.00'), ['categorie' => 'x']), 'categorie'];
        foreach ($cas as $nom => [$donnees, $champ]) {
            try {
                $this->service->creer($this->admin, $donnees);
                self::fail('Refus attendu : '.$nom);
            } catch (ValidationException $e) {
                self::assertArrayHasKey($champ, $e->errors(), $nom);
            }
        }
        self::assertSame(0, DB::table('refacturations_internes_023')->count());
    }

    public function test_societe_inactive_refusee(): void
    {
        DB::table('societes')->where('id', $this->b)->update(['actif' => 0]);
        $this->expectException(ValidationException::class);
        $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '10.00'));
    }

    public function test_seule_la_direction_groupe_complete_ecrit(): void
    {
        foreach ([$this->lecteur, $this->local] as $acteur) {
            try {
                $this->service->creer($acteur, $this->donnees($this->a, $this->b, '10.00'));
                self::fail('403 attendu à la création');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $id = $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '10.00'));
        foreach ([$this->lecteur, $this->local] as $acteur) {
            try {
                $this->service->annuler($acteur, $id, 'Motif suffisant');
                self::fail('403 attendu à l’annulation');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        self::assertSame('active', DB::table('refacturations_internes_023')->where('id', $id)->value('statut'));
    }

    public function test_synthese_groupe_est_nette_a_zero(): void
    {
        $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '1000.00'));
        $this->service->creer($this->admin, $this->donnees($this->b, $this->a, '250.00'));
        $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '500.25'));
        $s = $this->service->synthese(self::ANNEE);
        $la = $this->ligne($s, $this->a);
        $lb = $this->ligne($s, $this->b);
        self::assertSame('1500.25', $la['emis']);
        self::assertSame('250.00', $la['recu']);
        self::assertSame('1250.25', $la['solde']);
        self::assertSame('250.00', $lb['emis']);
        self::assertSame('1500.25', $lb['recu']);
        self::assertSame('-1250.25', $lb['solde']);
        self::assertSame($s['groupe']['emis'], $s['groupe']['recu']);
        self::assertSame('0.00', $s['groupe']['ecart']);
        self::assertSame('1750.25', $s['groupe']['emis']);
        self::assertCount(2, $s['matrice']);
    }

    public function test_indicateur_groupe_inchange_et_societes_ajustees(): void
    {
        DB::table('ecritures_resultat_021h')->insert([
            'societe_id' => $this->a, 'date_comptable' => self::ANNEE.'-01-15', 'reference' => 'T023-CHARGE',
            'type' => 'charge', 'categorie' => 'administratif', 'libelle' => 'Charge de test',
            'montant_ht' => '400.00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '1000.00'));
        $s = $this->service->synthese(self::ANNEE);
        $la = $this->ligne($s, $this->a);
        $lb = $this->ligne($s, $this->b);
        self::assertSame('-400.00', $la['avant']);
        self::assertSame('600.00', $la['apres']);
        self::assertSame('0.00', $lb['avant']);
        self::assertSame('-1000.00', $lb['apres']);
        self::assertSame($s['groupe']['avant'], $s['groupe']['apres']);
        // Le résultat 021H lui-même n'est jamais modifié par la refacturation.
        self::assertSame('-400.00', (new CompteResultat021H())->lire($this->a, self::ANNEE)['total']['indicateur']);
        self::assertSame(0, DB::table('factures')->whereIn('societe_id', [$this->a, $this->b])->count());
    }

    public function test_annulation_retire_de_la_synthese_trace_et_non_rejouable(): void
    {
        $id = $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '300.00'));
        $this->service->annuler($this->admin, $id, 'Erreur de saisie du montant');
        $s = $this->service->synthese(self::ANNEE);
        self::assertSame('0.00', $this->ligne($s, $this->a)['emis']);
        self::assertSame('0.00', $s['groupe']['emis']);
        $ligne = DB::table('refacturations_internes_023')->where('id', $id)->first();
        self::assertSame('annulee', $ligne->statut);
        self::assertSame($this->admin->id, (int) $ligne->annule_par);
        foreach ([$this->a, $this->b] as $societe) {
            self::assertSame(1, DB::table('audit_log')->where('societe_id', $societe)
                ->where('row_id', $id)->where('action', 'update')->count());
        }
        try {
            $this->service->annuler($this->admin, $id, 'Deuxième tentative');
            self::fail('404 attendu sur une annulation répétée');
        } catch (HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
        try {
            $this->service->annuler($this->admin, 999999999, 'Inexistante ici');
            self::fail('404 attendu');
        } catch (HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
        $this->expectException(ValidationException::class);
        $autre = $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '5.00'));
        $this->service->annuler($this->admin, $autre, 'abc');
    }

    public function test_contraintes_sql_refusent_une_insertion_directe_incoherente(): void
    {
        $base = ['reference' => 'T023-DIRECT-1', 'societe_emettrice_id' => $this->a,
            'societe_beneficiaire_id' => $this->a, 'date_refacturation' => self::ANNEE.'-01-01',
            'categorie' => 'autre', 'libelle' => 'x', 'montant' => '10.00',
            'created_at' => now(), 'updated_at' => now()];
        foreach ([$base, array_merge($base, ['reference' => 'T023-DIRECT-2', 'societe_beneficiaire_id' => $this->b, 'montant' => '0.00'])] as $ligne) {
            try {
                DB::table('refacturations_internes_023')->insert($ligne);
                self::fail('Contrainte CHECK attendue');
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_regles_du_formulaire(): void
    {
        $regles = (new CreerRefacturationInterne023Request())->rules();
        $valide = $this->donnees($this->a, $this->b, '1500.50');
        self::assertTrue(Validator::make($valide, $regles)->passes());
        foreach ([['montant' => '1 500'], ['montant' => '12,50'], ['montant' => '-1'], ['montant' => '1.234'],
            ['societe_beneficiaire_id' => $this->a], ['categorie' => 'inconnue'], ['libelle' => 'ab']] as $mauvais) {
            self::assertTrue(Validator::make(array_merge($valide, $mauvais), $regles)->fails(), json_encode($mauvais));
        }
    }

    public function test_routes_protegees_par_la_chaine_de_securite(): void
    {
        foreach (['refact023.index', 'refact023.store', 'refact023.annuler'] as $nom) {
            $route = Route::getRoutes()->getByName($nom);
            self::assertNotNull($route, $nom);
            $middlewares = $route->gatherMiddleware();
            self::assertContains('auth', $middlewares, $nom);
            self::assertContains(VerifierMfaFortitude::class, $middlewares, $nom);
            self::assertContains(LectureGroupeSeulement::class, $middlewares, $nom);
        }
        self::assertSame(['POST'], Route::getRoutes()->getByName('refact023.store')->methods());
        self::assertContains('PATCH', Route::getRoutes()->getByName('refact023.annuler')->methods());
    }

    public function test_page_se_rend_et_echappe_le_contenu(): void
    {
        $donnees = $this->donnees($this->a, $this->b, '42.00');
        $donnees['libelle'] = '<script>alert(1)</script>';
        $this->service->creer($this->admin, $donnees);
        $this->actingAs($this->admin);
        session()->put('societe_active_id', $this->a);
        // Hors requête web, le middleware qui partage $errors ne s'exécute pas.
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $vue = view('refact023.index', [
            'annee' => self::ANNEE, 'synthese' => $this->service->synthese(self::ANNEE),
            'lignes' => $this->service->liste(self::ANNEE),
            'societes' => DB::table('societes')->where('actif', 1)->get(['id', 'code', 'nom']),
            'categories' => RefacturationInterne023::CATEGORIES, 'peutEcrire' => true,
        ]);
        $html = $vue->render();
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('Refacturation interne de gestion', $html);
    }
}
