# Fortitude — Livraison 021-B : fixtures de test indépendantes des sociétés actives

Correctif ciblé des six tests Feature ; **ne modifie pas le code métier**. Deux sociétés temporaires sont créées avec des clés primaires disponibles, puis supprimées par rollback. Nécessite la livraison 021-A et la migration 021 uniquement sur `fortitude_test`.

### FILE: tests/Feature/Catalogue021Test.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/** Transactions sans RefreshDatabase, écriture autorisée exclusivement sur fortitude_test. */
final class Catalogue021Test extends TestCase
{
    private int $a;
    private int $b;
    private User $direction;
    private User $lecture;

    protected function setUp(): void
    {
        parent::setUp();
        $cfg = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || ($cfg['database'] ?? '') !== 'fortitude_test'
            || ($cfg['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($cfg['port'] ?? '') !== '3307') {
            throw new LogicException('ARRÊT : tests 021 sur fortitude_test / fortitude_test_user :3307 uniquement.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || ! str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : base MySQL réelle non conforme.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'catalogue_references_021'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException('Migration ou table absente : '.$table);
            }
        }
        // L'environnement de test peut ne contenir AUCUNE societe active.
        // Le schema historique impose societes.id TINYINT UNSIGNED (1..255).
        // On choisit deux identifiants libres, INSERES EXPLICITEMENT :
        // pas de consommation du compteur AUTO_INCREMENT, pas de modification
        // de societes existantes. La transaction efface toutes les fixtures.
        DB::beginTransaction();
        try {
            $utilises = array_fill_keys(array_map('intval',
                DB::table('societes')->pluck('id')->all()), true);
            $libres = [];
            for ($id = 254; $id >= 1 && count($libres) < 2; --$id) {
                if (! isset($utilises[$id])) {
                    $libres[] = $id;
                }
            }
            if (count($libres) !== 2) {
                throw new LogicException(
                    'ARRÊT : deux identifiants société libres (1 à 254) sont requis dans fortitude_test.'
                );
            }
            [$this->a, $this->b] = $libres;
            foreach ([$this->a, $this->b] as $id) {
                DB::table('societes')->insert([
                    'id' => $id,
                    'code' => 'T021F'.$id,
                    'nom' => 'Fixture catalogue '.$id,
                    'actif' => 1,
                ]);
            }
            $this->direction = $this->user('direction021', 'aucun');
            $this->lecture = $this->user('lecture021', 'lecture');
            DB::table('user_societes')->insert([
                'user_id' => $this->direction->id,
                'societe_id' => $this->a,
                'role' => 'direction',
            ]);
        } catch (\Throwable $erreur) {
            DB::rollBack();
            throw $erreur;
        }
    }

    protected function tearDown(): void
    {
        try {
            while (DB::transactionLevel() > 0) { DB::rollBack(); }
        } finally {
            parent::tearDown();
        }
    }

    private function user(string $nom, string $groupe): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'nom'=>$nom,'email'=>$nom.'@example.test',
            'password_hash'=>password_hash('FortitudeTest021!', PASSWORD_ARGON2ID),
            'acces_groupe'=>$groupe,'actif'=>1,
        ]);
        return User::query()->findOrFail($id);
    }

    private function connecter(User $user, int $societe): void
    {
        $this->actingAs($user)->withSession([
            'societe_active_id'=>$societe,
            'fortitude_mfa_user_id'=>$user->id,
        ]);
    }

    private function donnees(string $code = 'TEST-021'): array
    {
        return [
            'code'=>$code,'nom'=>'Prestation de test','categorie'=>'Sécurité',
            'nature'=>'service','frequence'=>'mensuel','unite'=>'forfait',
            'prix_ht'=>'125000.00','tva_taux'=>'0.2000','description'=>'Essai',
        ];
    }

    private function inserer(int $societe, string $code = 'C-021'): int
    {
        return (int) DB::table('catalogue_references_021')->insertGetId(array_merge($this->donnees($code), [
            'societe_id'=>$societe,'actif'=>1,'created_by'=>(int)$this->direction->id,
            'created_at'=>now(),'updated_at'=>now(),
        ]));
    }

    public function test_creation_et_journal_dans_societe_active(): void
    {
        $this->connecter($this->direction, $this->a);
        $this->post(route('catalogue021.store'), array_merge($this->donnees(), ['societe_id'=>$this->b]))
            ->assertRedirect(route('catalogue021.index'));
        $element = DB::table('catalogue_references_021')->where('code','TEST-021')->first();
        self::assertNotNull($element);
        self::assertSame($this->a, (int) $element->societe_id);
        self::assertSame('125000.00', $element->prix_ht);
        self::assertSame(1, DB::table('audit_log')->where('table_name','catalogue_references_021')
            ->where('row_id',$element->id)->where('action','create')->count());
    }

    public function test_lecture_groupe_autorisee_sans_edition(): void
    {
        $this->inserer($this->a);
        $this->connecter($this->lecture, $this->a);
        $this->get(route('catalogue021.index'))->assertOk()->assertSee('Consultation seule');
        $this->post(route('catalogue021.store'), $this->donnees())->assertForbidden();
        $this->patch(route('catalogue021.statut', ['reference'=>1]), ['actif'=>'0'])->assertForbidden();
    }

    public function test_isolation_de_la_liste_et_de_la_fiche(): void
    {
        $this->inserer($this->a, 'VISIBLE');
        $etranger = $this->inserer($this->b, 'SECRET021');
        $this->connecter($this->direction, $this->a);
        $this->get(route('catalogue021.index'))->assertOk()->assertSee('VISIBLE')->assertDontSee('SECRET021');
        $this->get(route('catalogue021.edit', ['reference'=>$etranger]))->assertNotFound();
        $this->put(route('catalogue021.update', ['reference'=>$etranger]), $this->donnees('AUTRE'))->assertNotFound();
        $this->patch(route('catalogue021.statut', ['reference'=>$etranger]), ['actif'=>'0'])->assertNotFound();
    }

    public function test_codes_identiques_possible_entre_societes_et_interdits_en_local(): void
    {
        $this->inserer($this->b, 'COMMUN');
        $this->connecter($this->direction, $this->a);
        $this->post(route('catalogue021.store'), $this->donnees('COMMUN'))->assertRedirect(route('catalogue021.index'));
        $this->post(route('catalogue021.store'), $this->donnees('COMMUN'))->assertSessionHasErrors('code');
    }

    public function test_validation_prix_tva_et_produit_recurrent(): void
    {
        $this->connecter($this->direction, $this->a);
        $this->post(route('catalogue021.store'), array_merge($this->donnees(), ['prix_ht'=>'-12','tva_taux'=>'1.2']))
            ->assertSessionHasErrors(['prix_ht', 'tva_taux']);
        $this->post(route('catalogue021.store'), array_merge($this->donnees(), ['nature'=>'produit']))
            ->assertSessionHasErrors('frequence');
    }

    public function test_modification_et_desactivation_sont_auditees(): void
    {
        $id = $this->inserer($this->a);
        $this->connecter($this->direction, $this->a);
        $this->put(route('catalogue021.update',['reference'=>$id]), array_merge($this->donnees('C-021'), ['prix_ht'=>'135000.00']))
            ->assertRedirect(route('catalogue021.edit', ['reference'=>$id]));
        $this->patch(route('catalogue021.statut',['reference'=>$id]), ['actif'=>'0'])
            ->assertRedirect(route('catalogue021.index'));
        $element = DB::table('catalogue_references_021')->where('id',$id)->first();
        self::assertSame('135000.00', $element->prix_ht);
        self::assertSame(0, (int) $element->actif);
        self::assertSame(2, DB::table('audit_log')->where('table_name','catalogue_references_021')
            ->where('row_id',$id)->where('action','update')->count());
    }
}
```
