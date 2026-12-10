# Fortitude — Livraison 021D-A : Correction compilation Blade « Statistiques par période »

**Cause :** l'association de directives `@php($variable=...)` avec des blocs `@php ... @endphp` dans `resources/views/statistiques/periode.blade.php` peut produire un PHP compilé malformé (erreur 500 « fin de fichier inattendue » sur Laravel). La livraison 021-D ne testait que la source, et non sa compilation par Blade.

**Correctif limité :** remplacement des deux affectations `@php(...)` par des blocs `@php ... @endphp` correctement fermés, clarification du `@else`. Ajout de deux tests de régression dont un qui compile réellement le template Laravel puis fait vérifier le code par `token_get_all(..., TOKEN_PARSE)` **sans l'exécuter**. Aucun calcul comptable, contrôle d'accès, service, requête SQL, navigation ou donnée métier n'est modifié.

**Installation** : la livraison 021-D doit déjà être appliquée. Déposer ce fichier dans `C:\xampp\htdocs\fortitude`, puis exécuter séparément :

```cmd
cd C:\xampp\htdocs\fortitude
php apply_patch.php livraison_021da_correctif_compilation_blade.md
php artisan view:clear
vendor\bin\phpunit -c phpunit.fortitude021d.xml
php artisan view:cache
```

**Résultat attendu : 12 tests** (10 précédents + 2 tests Blade), sans erreur. Si `view:cache` échoue, ne pas conclure que le problème est résolu ; fournir le message précis. Enfin, recharger `http://127.0.0.1:8000/statistiques-periode` (Ctrl+F5) et vérifier les valeurs et rubriques déroulantes. Aucun `migrate` nécessaire.

### FILE: resources/views/statistiques/periode.blade.php | MODE: replace
```blade
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021d.css') }}?v=1">
<div class="s021d-page">
<header class="s021d-header">
    <div><p class="s021d-eyebrow">FINANCE / ANALYSE</p><h1>Statistiques par période</h1>
    <p>Les chiffres essentiels d'abord, les contrôles et les détails disponibles à la demande.</p></div>
    <a href="{{ route('pilotage021c.index') }}">Pilotage financier →</a>
</header>
<form method="get" action="{{ route('statistiques.periode') }}" class="s021d-filters">
    <label for="s021d-du">Du <input type="date" id="s021d-du" name="du" value="{{ $rapport['du'] }}" required></label>
    <label for="s021d-au">Au <input type="date" id="s021d-au" name="au" value="{{ $rapport['au'] }}" required></label>
    <button type="submit">Actualiser</button>
    <small>Dates inclusives · maximum 60 semaines ISO</small>
    @if($errors->any()) <p class="s021d-error" role="alert">{{ $errors->first() }}</p> @endif
</form>
@php
    $argent = static fn($v) => \App\Support\Montant::afficher((string)$v);
    $labels = ['encaisse'=>'Encaissements valides','facture'=>'Facturé TTC','avoir'=>'Avoirs émis'];
    $delaiLabels = ['0_30'=>'0 à 30 jours','31_60'=>'31 à 60 jours','plus_60'=>'Plus de 60 jours','avant_facture'=>'Avant la date de facture','sans_facture'=>'Sans facture d’origine rapprochable'];
@endphp
<section class="s021d-kpis" aria-label="Synthèse de la période">
    @foreach($labels as $cle=>$libelle)
    @php
        $cmp = $analyse021d['comparaison'][$cle];
    @endphp
    <article class="s021d-kpi">
        <span>{{ $libelle }}</span><strong>{{ $argent($cmp['courant']) }}</strong>
        <small>{{ $rapport[$cle]['nombre'] }} écriture(s) · période sélectionnée</small>
        <small class="s021d-delta">Écart période précédente : {{ $argent($cmp['ecart']) }}
          @if($cmp['pourcentage'] !== null) ({{ $cmp['pourcentage'] > 0 ? '+' : '' }}{{ number_format($cmp['pourcentage'],1,',',' ') }} %)
          @else
            (base précédente nulle)
          @endif</small>
    </article>
    @endforeach
    <article class="s021d-kpi"><span>Encaissements rejetés</span><strong>{{ $argent($rapport['rejete']['total']) }}</strong><small>{{ $rapport['rejete']['nombre'] }} rejet(s) · exclus des encaissements valides</small></article>
</section>
<p class="s021d-note">Comparaison avec les {{ $analyse021d['periode']['jours'] }} jours immédiatement antérieurs (du {{ $analyse021d['periode']['du'] }} au {{ $analyse021d['periode']['au'] }}). Les encaissements suivent la date de paiement et le facturé la date de facture : ces mesures ne constituent pas un taux de recouvrement d'une cohorte.</p>
<details class="s021d-section" open>
    <summary><span>Évolution mensuelle</span><small>Facturé TTC et encaissements valides · graphique léger</small></summary>
    <div class="s021d-body">
        <div class="s021d-legend"><span><i class="s021d-key s021d-key-bill"></i> Facturé TTC</span><span><i class="s021d-key s021d-key-pay"></i> Encaissé</span></div>
        <div class="s021d-months" role="img" aria-label="Comparaison du facturé TTC et des encaissements par mois, valeurs détaillées dans le tableau ci-dessous">
            @forelse($analyse021d['mois'] as $m)
            <div class="s021d-month"><span>{{ $m['cle'] }}</span>
                <div class="s021d-tracks">
                    <div class="s021d-track"><span class="s021d-bar s021d-bar-bill" style="width:{{ $m['largeur_facture'] }}%"></span></div>
                    <div class="s021d-track"><span class="s021d-bar s021d-bar-pay" style="width:{{ $m['largeur_encaisse'] }}%"></span></div>
                </div>
            </div>
            @empty <p>Aucune écriture sur cette période.</p>
            @endforelse
        </div>
        <div class="s021d-table-wrap"><table><thead><tr><th>Mois</th><th class="s021d-num">Facturé TTC</th><th class="s021d-num">Encaissé</th><th class="s021d-num">Avoirs émis</th></tr></thead><tbody>
            @forelse($analyse021d['mois'] as $m)<tr><th scope="row">{{ $m['cle'] }}</th><td class="s021d-num">{{ $argent($m['facture']) }}</td><td class="s021d-num">{{ $argent($m['encaisse']) }}</td><td class="s021d-num">{{ $argent($m['avoir']) }}</td></tr>
            @empty <tr><td colspan="4">Aucune écriture pour cette période.</td></tr>@endforelse
        </tbody></table></div>
    </div>
</details>
<details class="s021d-section">
    <summary><span>Délais facture → encaissement</span><small>0–30 j, 31–60 j, +60 j, encaissements non rapprochés</small></summary>
    <div class="s021d-body">
        <p class="s021d-note">Répartition des paiements reçus pendant la période, calculée en jours entre la facture d'origine et le règlement. Les paiements sans facture rapprochable et ceux reçus avant la date de facture sont montrés séparément, sans être artificiellement classés comme rapides.</p>
        <div class="s021d-table-wrap"><table><thead><tr><th>Tranche</th><th class="s021d-num">Paiements</th><th class="s021d-num">Montant encaissé</th></tr></thead><tbody>
            @foreach($analyse021d['delais'] as $d)<tr><th scope="row">{{ $delaiLabels[$d['cle']] ?? $d['cle'] }}</th><td class="s021d-num">{{ $d['nombre'] }}</td><td class="s021d-num">{{ $argent($d['montant']) }}</td></tr>@endforeach
        </tbody></table></div>
        <p class="s021d-note">Les reprises Sage ne sont pas traitées comme de nouvelles factures d'origine dans le calcul du délai. Les montants des cinq catégories doivent ensemble correspondre au total encaissé hors rejets.</p>
    </div>
</details>
<details class="s021d-section">
    <summary><span>Répartition des règlements</span><small>Statuts, modes et comptes de réception</small></summary>
    <div class="s021d-body">
        <h3>Par statut</h3><div class="s021d-table-wrap"><table><thead><tr><th>Statut</th><th class="s021d-num">Nombre</th><th class="s021d-num">Montant</th></tr></thead><tbody>
        @foreach($rapport['statuts'] as $s)<tr><td>{{ ['credite'=>'Crédité','depose'=>'Déposé','recu_non_depose'=>'Reçu non déposé','rejete'=>'Rejeté'][$s['code']] ?? $s['code'] }}</td><td class="s021d-num">{{ $s['nombre'] }}</td><td class="s021d-num">{{ $argent($s['total']) }}</td></tr>@endforeach
        </tbody></table></div>
        <h3>Par mode de paiement</h3><div class="s021d-table-wrap"><table><thead><tr><th>Mode</th><th class="s021d-num">Nombre</th><th class="s021d-num">Montant</th></tr></thead><tbody>
        @forelse($rapport['modes'] as $m)<tr><td>{{ $m['libelle'] }}</td><td class="s021d-num">{{ $m['nombre'] }}</td><td class="s021d-num">{{ $argent($m['total']) }}</td></tr>@empty<tr><td colspan="3">Aucun règlement valide.</td></tr>@endforelse
        </tbody></table></div>
        <h3>Par compte de réception</h3><div class="s021d-table-wrap"><table><thead><tr><th>Compte</th><th class="s021d-num">Nombre</th><th class="s021d-num">Montant</th></tr></thead><tbody>
        @forelse($rapport['comptes'] as $c)<tr><td>{{ $c['libelle'] }}</td><td class="s021d-num">{{ $c['nombre'] }}</td><td class="s021d-num">{{ $argent($c['total']) }}</td></tr>@empty<tr><td colspan="3">Aucun règlement valide.</td></tr>@endforelse
        </tbody></table></div>
        <p class="s021d-note">Les rejets sont inclus dans « Par statut » à titre informatif, mais exclus des modes, comptes et cumuls.</p>
    </div>
</details>
<details class="s021d-section">
    <summary><span>Suivi hebdomadaire et cumul</span><small>Semaines ISO, évolution du montant encaissé vs semaine précédente</small></summary>
    <div class="s021d-body">
        <p class="s021d-note">Semaines ISO (lundi–dimanche), éventuellement tronquées en bordure de période. Une hausse ou baisse sur une semaine partielle n'est pas nécessairement représentative.</p>
        <div class="s021d-table-wrap"><table><thead><tr><th>Semaine</th><th>Du</th><th>Au</th><th class="s021d-num">Nb paiements</th><th class="s021d-num">Encaissé</th><th class="s021d-num">Variation</th><th class="s021d-num">Facturé TTC</th><th class="s021d-num">Avoirs</th><th class="s021d-num">Cumul encaissé</th></tr></thead><tbody>
        @foreach($analyse021d['semaines'] as $s)
        <tr><th scope="row">{{ substr($s['cle'],0,4) }}-S{{ substr($s['cle'],4,2) }}</th><td>{{ $s['debut'] }}</td><td>{{ $s['fin'] }}</td><td class="s021d-num">{{ $s['nombre_encaisse'] }}</td><td class="s021d-num">{{ $argent($s['encaisse']) }}</td><td class="s021d-num">{{ $s['evolution_encaisse']===null ? '—' : ($s['evolution_encaisse']>0 ? '+' : '').number_format($s['evolution_encaisse'],1,',',' ').' %' }}</td><td class="s021d-num">{{ $argent($s['facture']) }}</td><td class="s021d-num">{{ $argent($s['avoir']) }}</td><td class="s021d-num">{{ $argent($s['cumul_encaisse']) }}</td></tr>
        @endforeach
        </tbody></table></div>
    </div>
</details>
<details class="s021d-section">
    <summary><span>Contrôles de cohérence et définitions</span><small>Rapprochement hebdomadaire, exceptions, périmètre comptable</small></summary>
    <div class="s021d-body">
        @php
        $ecarts=$rapport['controle'];
        $coherent=$ecarts['ecart_encaisse']==='0.00' && $ecarts['ecart_facture']==='0.00' && $ecarts['ecart_avoir']==='0.00'
            && $ecarts['ecart_nombre_encaisse']===0 && $ecarts['ecart_nombre_facture']===0 && $ecarts['ecart_nombre_avoir']===0;
        @endphp
        <p class="{{ $coherent ? 's021d-ok' : 's021d-error' }}" role="status">{{ $coherent ? 'Totaux hebdomadaires conformes aux totaux de période.' : 'Écart détecté : vérification des regroupements nécessaire.' }}</p>
        <div class="s021d-table-wrap"><table><thead><tr><th>Mesure</th><th class="s021d-num">Écart de montant</th><th class="s021d-num">Écart de nombre</th></tr></thead><tbody>
            <tr><td>Encaissements</td><td class="s021d-num">{{ $argent($ecarts['ecart_encaisse']) }}</td><td class="s021d-num">{{ $ecarts['ecart_nombre_encaisse'] }}</td></tr>
            <tr><td>Factures</td><td class="s021d-num">{{ $argent($ecarts['ecart_facture']) }}</td><td class="s021d-num">{{ $ecarts['ecart_nombre_facture'] }}</td></tr>
            <tr><td>Avoirs</td><td class="s021d-num">{{ $argent($ecarts['ecart_avoir']) }}</td><td class="s021d-num">{{ $ecarts['ecart_nombre_avoir'] }}</td></tr>
        </tbody></table></div>
        <h3>Concordance des analyses complémentaires</h3>
        <div class="s021d-table-wrap"><table><thead><tr><th>Contrôle</th><th class="s021d-num">Écart</th></tr></thead><tbody>
            @foreach(['ecart_mensuel_encaisse'=>'Encaissé vs mois','ecart_mensuel_facture'=>'Facturé vs mois','ecart_mensuel_avoir'=>'Avoirs vs mois','ecart_delais_encaisse'=>'Encaissé vs tranches de délai'] as $code=>$nom)
            @php
            $ecart = $analyse021d['controles021d'][$code];
            @endphp
            <tr><td>{{ $nom }}</td><td class="s021d-num {{ $ecart==='0.00' ? 's021d-ok' : 's021d-error' }}">{{ $argent($ecart) }}</td></tr>
            @endforeach
        </tbody></table></div>
        <p class="s021d-note">Le facturé TTC est le brut émis pendant la période hors reprises Sage. Les avoirs émis sont suivis séparément. L'encaissé correspond aux règlements datés de la période hors rejets ; cela inclut les règlements de factures d'autres exercices.</p>
        <p class="s021d-note">Le « délai facture → paiement » n'est pas le délai de retard après échéance. Les factures sans rapprochement fiable sont isolées au lieu d'être affectées arbitrairement à une tranche.</p>
    </div>
</details>
</div>
@endsection
```

### FILE: tests/Unit/StatistiquesPeriode021DBladeTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\TestCase;

final class StatistiquesPeriode021DBladeTest extends TestCase
{
    private static function source(): string
    {
        $source = file_get_contents(__DIR__.'/../../resources/views/statistiques/periode.blade.php');
        self::assertNotFalse($source);
        return $source;
    }

    public function test_blade_ne_melange_pas_php_inline_et_blocs_php(): void
    {
        $source = self::source();
        self::assertDoesNotMatchRegularExpression('/@php\s*\(/', $source);
        self::assertSame(substr_count($source, '@php'), substr_count($source, '@endphp'));
        self::assertStringContainsString("$"."cmp = $"."analyse021d['comparaison'][$"."cle]", $source);
        self::assertStringContainsString("$"."ecart = $"."analyse021d['controles021d'][$"."code]", $source);
    }

    public function test_compilation_blade_genere_du_php_syntaxiquement_valide(): void
    {
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $compiled = $compiler->compileString(self::source());
        self::assertStringNotContainsString('@php(', $compiled);
        // TOKEN_PARSE fait analyser le PHP par le parseur PHP, sans exécuter la vue
        // ni charger des données ou modifier une base MySQL.
        // Il détecte notamment les directives @if/@foreach non refermées.
        $tokens = token_get_all($compiled, TOKEN_PARSE);
        self::assertNotEmpty($tokens);
    }
}
```

### FILE: phpunit.fortitude021d.xml | MODE: replace
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 021-D — statistiques par période"><file>tests/Unit/StatistiquesPeriode021DTest.php</file><file>tests/Unit/StatistiquesPeriode021DBladeTest.php</file></testsuite></testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
```

