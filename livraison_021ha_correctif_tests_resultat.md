# Fortitude — Livraison 021H-A : correction des fixtures PHPUnit du compte de résultat

Correctif **ciblé uniquement sur les tests** de la livraison 021-H. Les trois tests Feature utilisent une société temporaire dans `fortitude_test`, indépendamment des sociétés préexistantes. Aucune modification des calculs financiers, des vues ou des tables de la base principale.

### FILE: tests/Feature/CompteResultat021HFeatureTest.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CompteResultat021H;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class CompteResultat021HFeatureTest extends TestCase
{
    private int $societe;

    protected function setUp(): void
    {
        parent::setUp();
        // Vérifier la connexion effective AVANT toute écriture. Interdire un lancement
        // accidentel sur fortitude ou avec un compte MySQL de production.
        if (config('app.env') !== 'testing'
            || config('database.default') !== 'mysql'
            || DB::connection()->getDatabaseName() !== 'fortitude_test') {
            throw new \LogicException('ARRÊT : tests 021-H uniquement dans fortitude_test (environnement testing).');
        }
        $configuration = config('database.connections.mysql');
        if (($configuration['database'] ?? null) !== 'fortitude_test'
            || ($configuration['username'] ?? null) !== 'fortitude_test_user'
            || (string) ($configuration['port'] ?? '') !== '3307') {
            throw new \LogicException('ARRÊT : connexion attendue fortitude_test_user sur port 3307.');
        }
        $identite = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($identite->nom ?? null) !== 'fortitude_test'
            || ! str_starts_with((string) ($identite->compte ?? ''), 'fortitude_test_user@')) {
            throw new \LogicException('ARRÊT : connexion MySQL réelle différente de fortitude_test.');
        }
        foreach (['societes', 'clients', 'factures', 'fournisseurs_factures', 'ecritures_resultat_021h'] as $table) {
            if (! \Illuminate\Support\Facades\Schema::hasTable($table)) {
                throw new \LogicException('ARRÊT : table requise absente dans fortitude_test : '.$table);
            }
        }

        // La base de tests peut être dépourvue de sociétés. La clé primaire
        // societes.id est TINYINT UNSIGNED (1 à 255) : la renseigner explicitement
        // évite d'épuiser AUTO_INCREMENT, même après annulation des transactions.
        DB::beginTransaction();
        try {
            $occupes = array_fill_keys(array_map('intval',
                DB::table('societes')->pluck('id')->all()), true);
            $idLibre = null;
            for ($id = 254; $id >= 1; --$id) {
                if (! isset($occupes[$id])) {
                    $idLibre = $id;
                    break;
                }
            }
            if ($idLibre === null) {
                throw new \LogicException('ARRÊT : aucun identifiant société libre (1 à 254) dans fortitude_test.');
            }
            DB::table('societes')->insert([
                'id' => $idLibre,
                'code' => 'T021H'.$idLibre,
                'nom' => 'Société temporaire — test 021-H',
                'actif' => 1,
            ]);
            $this->societe = $idLibre;
        } catch (\Throwable $erreur) {
            DB::rollBack();
            throw $erreur;
        }
    }

    protected function tearDown(): void
    {
        try {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function entree(string $reference,string $type,string $categorie,string $montant,string $source='aucune',?int $sourceId=null): array
    {
        return ['date_comptable'=>'2026-03-05','reference'=>$reference,'type'=>$type,'categorie'=>$categorie,
            'libelle'=>'Écriture de recette de test','montant_ht'=>$montant,'source_type'=>$source,
            'source_id'=>$sourceId,'reference_piece'=>'PIECE-TEST'];
    }

    public function test_facture_ht_charge_et_reduction_produisent_le_resultat_attendu(): void
    {
        $s=new CompteResultat021H();
        $avant=$s->lire($this->societe,2026);
        $client=DB::table('clients')->insertGetId(['societe_id'=>$this->societe,'code'=>'TEST-RH','nom'=>'Client de test']);
        DB::table('factures')->insert([
            ['societe_id'=>$this->societe,'numero'=>'RH-F-001','client_id'=>$client,'date_facture'=>'2026-03-02','montant_ht'=>'1000.00','tva'=>'200.00','origine'=>'facture'],
            ['societe_id'=>$this->societe,'numero'=>'RH-REP-01','client_id'=>$client,'date_facture'=>'2026-03-02','montant_ht'=>'900.00','tva'=>'0.00','origine'=>'reprise_solde'],
        ]);
        $s=new CompteResultat021H();
        $s->enregistrer($this->societe,$this->entree('RH-C-001','charge','personnel','400.00'),null);
        $s->enregistrer($this->societe,$this->entree('RH-P-001','autre_produit','autre_produit','100.00'),null);
        $s->enregistrer($this->societe,$this->entree('RH-A-001','reduction_ventes_ht','avoir_ht','50.00'),null);
        $b=$s->lire($this->societe,2026);
        self::assertSame((string)\Brick\Math\BigDecimal::of($avant['total']['ventes'])->plus('1000.00')->toScale(2),$b['total']['ventes']);
        self::assertSame((string)\Brick\Math\BigDecimal::of($avant['total']['charges'])->plus('400.00')->toScale(2),$b['total']['charges']);
        self::assertSame((string)\Brick\Math\BigDecimal::of($avant['total']['indicateur'])->plus('650.00')->toScale(2),$b['total']['indicateur']);
        self::assertSame((string)\Brick\Math\BigDecimal::of($avant['mois'][3]['indicateur'])->plus('650.00')->toScale(2),$b['mois'][3]['indicateur']);
    }

    public function test_source_fournisseur_non_duplicable_et_annulation_traçable(): void
    {
        $s=new CompteResultat021H();
        $avant=$s->lire($this->societe,2026);
        $facture=DB::table('fournisseurs_factures')->insertGetId([
            'societe_id'=>$this->societe,'reference'=>'RH-FRN-001','fournisseur'=>'Fournisseur test',
            'date_facture'=>'2026-03-04','montant_ttc'=>'120.00',
        ]);
        $s->enregistrer($this->societe,$this->entree('RH-C-002','charge','achat','100.00','facture_fournisseur',$facture),null);
        try {
            $s->enregistrer($this->societe,$this->entree('RH-C-003','charge','achat','100.00','facture_fournisseur',$facture),null);
            self::fail('Une source active ne doit pas être doublonnée.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('source_id',$e->errors());
        }
        $id=(int)DB::table('ecritures_resultat_021h')->where('societe_id',$this->societe)->value('id');
        $s->annuler($this->societe,$id,null,'Erreur de classement');
        $ligne=DB::table('ecritures_resultat_021h')->where('id',$id)->first();
        self::assertSame('annule',$ligne->statut);
        self::assertSame('Erreur de classement',$ligne->motif_annulation);
        $s->enregistrer($this->societe,$this->entree('RH-C-004','charge','achat','80.00','facture_fournisseur',$facture),null);
        self::assertSame((string)\Brick\Math\BigDecimal::of($avant['total']['charges'])->plus('80.00')->toScale(2),$s->lire($this->societe,2026)['total']['charges']);
    }

    public function test_vues_blade_compilent_en_php_valide(): void
    {
        foreach(['index','groupe'] as $nom) {
            $chemin=resource_path('views/resultats021h/'.$nom.'.blade.php');
            $compile=Blade::compileString((string)file_get_contents($chemin));
            try {
                // Le code est analysé mais jamais exécuté. Aucun accès aux données affichées.
                eval('if (false) { ?>'.$compile.'<?php }');
            } catch (\ParseError $e) {
                self::fail('Erreur de compilation Blade dans '.$nom.' : '.$e->getMessage());
            }
            self::assertNotSame('',$compile);
        }
    }
}
```
