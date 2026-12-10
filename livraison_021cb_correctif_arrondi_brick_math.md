# Fortitude — Livraison 021C-B : correction runtime Brick\Math

**Cause confirmée :** l'énumération `Brick\Math\RoundingMode` utilise le nom de cas `HalfUp` ; `HALF_UP` n'est pas défini dans la version installée. Cette erreur n'était pas décelée par les tests 021-C précédents car la méthode de somme n'y était pas exécutée.

**Périmètre :** correction d'un seul appel à l'arrondi ; ajout d'un test unitaire réel sur les montants positifs, négatifs, vides et à grande précision. Aucun changement de requête SQL, schéma, donnée, permission ou logique financière V2.

**Pré-requis :** livraisons 021-C et 021C-A déjà appliquées. Le patch remplace deux fichiers, il ne doit pas être appliqué plusieurs fois.

### FILE: app/Support/Indicateurs021C.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Support;

/** Calculs d'affichage uniquement : les soldes restent déterminés par les vues V2. */
final class Indicateurs021C
{
    /** Somme exacte des DECIMAL MySQL, sans conversion monétaire en float. */
    public static function somme(iterable $lignes, string $champ): string
    {
        $total = \Brick\Math\BigDecimal::of('0.00');
        foreach ($lignes as $ligne) {
            $total = $total->plus((string) ($ligne->{$champ} ?? '0'));
        }
        return (string) $total->toScale(2, \Brick\Math\RoundingMode::HalfUp);
    }

    public static function trancheEcheance(int $jours): string
    {
        if ($jours < 0) { return 'echu'; }
        if ($jours <= 7) { return '0_7'; }
        if ($jours <= 15) { return '8_15'; }
        if ($jours <= 30) { return '16_30'; }
        return 'plus_30';
    }

    public static function tauxCouverture(float $net, float $restant): ?float
    {
        if ($net <= 0) { return null; }
        return min(100.0, max(0.0, 100.0 * ($net - $restant) / $net));
    }

    public static function risque(float $echu, float $trente, float $soixante, float $credit = 0): string
    {
        if ($echu <= 0) { return $credit > 0 ? 'credit_client' : 'a_jour'; }
        if ($soixante > 0 && $soixante * 2 >= $echu) { return 'critique'; }
        if ($soixante > 0) { return 'eleve'; }
        if ($trente > 0) { return 'moyen'; }
        return 'faible';
    }
}
```

### FILE: tests/Unit/PilotageFinancier021CTest.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Indicateurs021C;
use PHPUnit\Framework\TestCase;

final class PilotageFinancier021CTest extends TestCase
{
    public function test_tranches_echeance_sans_trou(): void
    {
        self::assertSame('echu',Indicateurs021C::trancheEcheance(-1));
        self::assertSame('0_7',Indicateurs021C::trancheEcheance(0));
        self::assertSame('0_7',Indicateurs021C::trancheEcheance(7));
        self::assertSame('8_15',Indicateurs021C::trancheEcheance(8));
        self::assertSame('8_15',Indicateurs021C::trancheEcheance(15));
        self::assertSame('16_30',Indicateurs021C::trancheEcheance(16));
        self::assertSame('16_30',Indicateurs021C::trancheEcheance(30));
        self::assertSame('plus_30',Indicateurs021C::trancheEcheance(31));
    }
    public function test_taux_couverture_avec_denomininateur_nul(): void
    {
        self::assertNull(Indicateurs021C::tauxCouverture(0,0));
        self::assertNull(Indicateurs021C::tauxCouverture(-5,0));
    }
    public function test_taux_couverture_bornes_et_partiel(): void
    {
        self::assertSame(0.0,Indicateurs021C::tauxCouverture(100,100));
        self::assertSame(50.0,Indicateurs021C::tauxCouverture(100,50));
        self::assertSame(100.0,Indicateurs021C::tauxCouverture(100,-30));
        self::assertSame(0.0,Indicateurs021C::tauxCouverture(100,130));
    }
    public function test_risque_reutilise_meme_logique_que_recouvrement(): void
    {
        self::assertSame('a_jour',Indicateurs021C::risque(0,0,0));
        self::assertSame('credit_client',Indicateurs021C::risque(0,0,0,1));
        self::assertSame('faible',Indicateurs021C::risque(100,0,0));
        self::assertSame('moyen',Indicateurs021C::risque(100,20,0));
        self::assertSame('eleve',Indicateurs021C::risque(100,0,30));
        self::assertSame('critique',Indicateurs021C::risque(100,0,50));
    }
    /** Vérifie le vrai calcul Brick\Math, et pas seulement la présence de code source. */
    public function test_somme_decimale_arrondi_half_up_reel(): void
    {
        self::assertSame('0.00', Indicateurs021C::somme([], 'montant'));
        self::assertSame('3.01', Indicateurs021C::somme([
            (object) ['montant' => '1.005'],
            (object) ['montant' => '2.00'],
        ], 'montant'));
        self::assertSame('-1.01', Indicateurs021C::somme([
            (object) ['montant' => '-1.005'],
        ], 'montant'));
        self::assertSame('1000000000000000.00', Indicateurs021C::somme([
            (object) ['montant' => '999999999999999.995'],
        ], 'montant'));
    }

    private function source(string $relative): string
    {
        $fichier=dirname(__DIR__,2).'/'.$relative;
        self::assertFileExists($fichier);
        return (string)file_get_contents($fichier);
    }
    public function test_droits_lecture_et_societe_active(): void
    {
        $s=$this->source('app/Http/Controllers/PilotageFinancier021CController.php');
        self::assertStringContainsString("Gate::authorize('viewAny', RecouvrementDossier::class)",$s);
        self::assertStringContainsString('SocieteActive::id($request->user())',$s);

    }
    public function test_service_filtre_chaque_population_sur_societe(): void
    {
        $s=$this->source('app/Services/PilotageFinancier021C.php');
        self::assertStringContainsString("->where('societe_id', \$societe)",$s);
        self::assertStringContainsString("->where('c.societe_id', \$societe)",$s);
        self::assertStringContainsString("->where('v.societe_id',\$societe)",$s);
        self::assertStringContainsString("->where('f.societe_id',\$societe)",$s);
        self::assertStringContainsString("->on('c.societe_id','=','f.societe_id')",$s);
    }
    public function test_stocks_separes_des_flux_par_date(): void
    {
        $s=$this->source('app/Services/PilotageFinancier021C.php');
        self::assertStringContainsString("->whereBetween('date_facture', [\$du, \$au])",$s);
        self::assertStringContainsString("->where('f.echeance','>=',\$date)",$s);
        self::assertStringContainsString("->where('v.total_du','>',0)",$s);
    }
    public function test_vue_graphiques_sobres_et_accordeons(): void
    {
        $view=$this->source('resources/views/pilotage021c/index.blade.php');
        self::assertGreaterThanOrEqual(4,substr_count($view,'<details'));
        self::assertStringContainsString('Top 20 des clients débiteurs',$view);
        self::assertStringContainsString('Factures à échoir',$view);
        $css=$this->source('public/css/fortitude021c.css');
        self::assertStringNotContainsString('border-left:4px',$css);
    }
    public function test_navigation_et_route_mfa(): void
    {
        self::assertStringContainsString('pilotage021c.index',$this->source('routes/web.php'));
        self::assertStringContainsString('pilotage021c.index',$this->source('resources/views/layouts/navigation019.blade.php'));
    }
}
```
