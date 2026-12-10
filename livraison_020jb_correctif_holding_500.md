# Livraison 020J-B — Résolution erreur HTTP 500 /holding

**Incident corrigé :** `Undefined variable $mensuelHolding020j` dans `resources/views/holding/index.blade.php`, ligne 71 (livraison 020-J). Les trois séries graphiques sont désormais construites par une classe PHP testable à partir du rapport Holding déjà autorisé et calculé, puis passées explicitement du contrôleur à Blade. Ainsi, le rendu de la page ne dépend plus de l'initialisation de variables au sein du template.

**Prérequis :** livraisons 020-I et 020-J déjà appliquées. 020J-A facultatif : ce correctif inclut la correction du test de 020J-A.

**Périmètre :** remplace uniquement le contrôleur Holding, sa vue et le test 020-J ; ajoute un petit préparateur de séries, 7 tests spécifiques et un fichier de configuration PHPUnit. Pas de migration, pas de SQL modifié, pas de modification des droits ou des calculs métiers. Toute personnalisation de la vue ou du contrôleur doit être fusionnée avant remplacement.

**Installation :** `php apply_patch.php livraison_020jb_correctif_holding_500.md`, `php artisan optimize:clear`, `vendor\bin\phpunit -c phpunit.fortitude020jb.xml`. Tester ensuite `http://127.0.0.1:8000/holding`.

### FILE: app/Support/SeriesHolding020JB.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Prépare uniquement les séries de présentation à partir du rapport Holding
 * déjà calculé et autorisé. Aucune requête supplémentaire ni arrondi métier.
 */
final class SeriesHolding020JB
{
    /**
     * @param array<string,mixed> $rapport Rapport de ConsolidationHolding
     * @return array<string, list<array{label:string,values:list<mixed>}>>
     */
    public static function depuisRapport(array $rapport, int $annee): array
    {
        $situation = $rapport['total']['situation'];

        return [
            'mensuelHolding020j' => array_map(
                static fn (array $mois): array => [
                    'label' => sprintf('%02d', (int) $mois['mois']),
                    'values' => [$mois['facture_n'], $mois['facture_n1']],
                ],
                $rapport['mensuel']
            ),
            'societesHolding020j' => array_map(
                static fn (array $societe): array => [
                    'label' => (string) $societe['nom'],
                    'values' => [$societe['annuel'][$annee]['facture_ttc']],
                ],
                $rapport['societes']
            ),
            'retardsHolding020j' => [
                ['label' => '0–30 j', 'values' => [$situation['tranche_0_30']]],
                ['label' => '31–60 j', 'values' => [$situation['tranche_31_60']]],
                ['label' => '+60 j', 'values' => [$situation['tranche_plus_60']]],
            ],
        ];
    }
}
```

### FILE: app/Http/Controllers/HoldingController.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ConsulterHoldingRequest;
use App\Services\ConsolidationHolding;
use App\Support\SeriesHolding020JB;
use Illuminate\Contracts\View\View;

final class HoldingController extends Controller
{
    public function __invoke(ConsulterHoldingRequest $request, ConsolidationHolding $service): View
    {
        $annee = (int) $request->validated('annee');
        $rapport = $service->calculer($request->user(), $annee);

        // Les variables doivent être remises à Blade explicitement :
        // l'initialisation dans le template 020-J provoquait une erreur 500.
        $series = SeriesHolding020JB::depuisRapport($rapport, $annee);

        return view('holding.index', array_merge(compact('rapport', 'annee'), $series));
    }
}
```

### FILE: resources/views/holding/index.blade.php | MODE: replace
```php
@extends('layouts.app')
@section('content')
<div class="page-heading">
    <div>
        <h1>Vue Holding</h1>
        <p class="muted">Consolidation en temps réel des sociétés enregistrées dans Fortitude Partners.</p>
    </div>
</div>
<form method="get" action="{{ route('holding.index') }}" class="finance-filters">
    <div class="field">
        <label for="annee">Année d'analyse</label>
        <input id="annee" name="annee" type="number" min="2001" max="2100" value="{{ $annee }}" required>
        @error('annee') <span role="alert" class="field-error">{{ $message }}</span> @enderror
    </div>
    <button type="submit">Actualiser</button>
    <span class="muted">Comparaison avec {{ $annee - 1 }} — situation des créances et dettes au {{ $rapport['date_situation'] }}.</span>
</form>

<p class="holding-coverage" role="status">{{ $rapport['nombre_societes'] }} société(s) enregistrée(s), dont {{ $rapport['nombre_actives'] }} active(s). Les sociétés non enregistrées ne sont pas incluses dans les totaux. Les sociétés inactives enregistrées restent comptabilisées.</p>

@php($n = $rapport['total']['annuel'][$annee])
@php($n1 = $rapport['total']['annuel'][$annee - 1])
@php($s = $rapport['total']['situation'])
<div class="finance-totals holding-totals">
    <article class="total-primary">
        <span>Facturé TTC {{ $annee }} — hors reprises Sage</span>
        <strong>{{ \App\Support\Montant::afficher($n['facture_ttc']) }}</strong>
        <small>{{ $n['nombre_factures'] }} facture(s) · {{ $annee - 1 }} : {{ \App\Support\Montant::afficher($n1['facture_ttc']) }}</small>
    </article>
    <article>
        <span>Facturé net {{ $annee }}</span>
        <strong>{{ \App\Support\Montant::afficher($n['facture_net']) }}</strong>
        <small>Avoirs imputés : {{ \App\Support\Montant::afficher($n['avoirs_imputes']) }}</small>
    </article>
    <article>
        <span>Encaissé {{ $annee }} — hors rejets</span>
        <strong>{{ \App\Support\Montant::afficher($n['encaisse']) }}</strong>
        <small>{{ $annee - 1 }} : {{ \App\Support\Montant::afficher($n1['encaisse']) }}</small>
    </article>
    <article>
        <span>Total dû clients — situation actuelle</span>
        <strong>{{ \App\Support\Montant::afficher($s['total_du']) }}</strong>
        <small>Échu {{ \App\Support\Montant::afficher($s['impaye_echu']) }} · non échu {{ \App\Support\Montant::afficher($s['non_echu']) }}</small>
    </article>
</div>



{{-- Les trois séries 020-J sont construites côté PHP par SeriesHolding020JB
     et transmises explicitement par HoldingController. --}}
<section class="ft-chart-card-020j ft-chart-primary-020j" aria-labelledby="titre-holding-020j">
    <div class="ft-chart-head-020j">
        <div><h2 id="titre-holding-020j">Évolution du facturé groupe</h2><p>12 mois · Facturé TTC hors reprises Sage · {{ $annee }} vs {{ $annee - 1 }}</p></div>
        <span class="ft-chart-unit-020j">MGA</span>
    </div>
    <div class="ft-chart-020j" data-ft-chart-type="line" data-ft-chart-title="Évolution du facturé TTC du groupe"
         data-ft-chart-labels="{{ json_encode([(string) $annee, (string) ($annee - 1)], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
         data-ft-chart-series="{{ json_encode($mensuelHolding020j, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
        <p>Graphique indisponible sans JavaScript : voir la rubrique « Évolution mensuelle comparée » ci-dessous.</p>
    </div>
</section>
<details class="ft-accordion-020h ft-chart-fold-020j">
    <summary class="ft-accordion-summary-020h"><span>Contribution des sociétés au facturé TTC</span><small>Comparaison {{ $annee }}</small></summary>
    <div class="ft-accordion-body-020h">
        <p class="ft-chart-intro-020j">Sociétés enregistrées uniquement, y compris sociétés inactives. Les montants exacts figurent dans « Synthèse par société ».</p>
        <div class="ft-chart-020j" data-ft-chart-type="bar" data-ft-chart-title="Facturé TTC par société"
             data-ft-chart-labels="{{ json_encode(['Facturé TTC'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
             data-ft-chart-series="{{ json_encode($societesHolding020j, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
            <p>Ouvrir « Synthèse par société » pour consulter les montants détaillés.</p>
        </div>
    </div>
</details>
<details class="ft-accordion-020h ft-chart-fold-020j">
    <summary class="ft-accordion-summary-020h"><span>Ancienneté des créances échues</span><small>Situation actuelle</small></summary>
    <div class="ft-accordion-body-020h">
        <p class="ft-chart-intro-020j">Balance âgée à la date de consultation, et non historique de l'année filtrée.</p>
        <div class="ft-chart-020j" data-ft-chart-type="bar" data-ft-chart-title="Créances échues par ancienneté"
             data-ft-chart-labels="{{ json_encode(['Créances échues'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
             data-ft-chart-series="{{ json_encode($retardsHolding020j, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
            <p>Ouvrir « Créances, trésorerie et fournisseurs » pour les montants exacts.</p>
        </div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Synthèse par société — comparaison des résultats</span><small>Détail des sociétés</small></summary>
    <div class="ft-accordion-body-020h">
<div class="table-scroll holding-table">
    <table>
        <thead><tr><th>Société</th><th>Statut</th><th class="money">Facturé TTC {{ $annee }}</th><th class="money">Facturé net</th><th class="money">Encaissé {{ $annee }}</th><th class="money">Échu actuel</th><th class="money">Total dû actuel</th><th class="money">Dette fournisseurs</th></tr></thead>
        <tbody>
        @forelse($rapport['societes'] as $societe)
            <tr>
                <td><strong>{{ $societe['nom'] }}</strong><br><small class="muted">{{ $societe['code'] }}</small></td>
                <td><span class="status {{ $societe['actif'] ? 'status-soldee' : 'status-rejete' }}">{{ $societe['actif'] ? 'Active' : 'Inactive' }}</span></td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['annuel'][$annee]['facture_ttc']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['annuel'][$annee]['facture_net']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['annuel'][$annee]['encaisse']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['situation']['impaye_echu']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['situation']['total_du']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['situation']['fournisseurs_restant']) }}</td>
            </tr>
        @empty
            <tr><td colspan="8">Aucune société enregistrée. La consolidation ne contient pas de données.</td></tr>
        @endforelse
        </tbody>
        <tfoot>
            <tr><th colspan="2">Total groupe</th>
                <th class="money">{{ \App\Support\Montant::afficher($n['facture_ttc']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($n['facture_net']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($n['encaisse']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($s['impaye_echu']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($s['total_du']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_restant']) }}</th>
            </tr>
        </tfoot>
    </table>
</div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Créances, trésorerie et fournisseurs</span><small>Situation actuelle</small></summary>
    <div class="ft-accordion-body-020h">
<div class="holding-sections">
    <section>
        <h2>Balance âgée — situation actuelle</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>0 à 30 jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['tranche_0_30']) }}</dd>
                <dt>31 à 60 jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['tranche_31_60']) }}</dd>
                <dt>Plus de 60 jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['tranche_plus_60']) }}</dd>
                <dt>Non échu</dt><dd class="money">{{ \App\Support\Montant::afficher($s['non_echu']) }}</dd>
                <dt>Crédits clients</dt><dd class="money">{{ \App\Support\Montant::afficher($s['credit']) }}</dd>
                <dt>Écart total dû</dt><dd class="money">{{ \App\Support\Montant::afficher($rapport['total']['controle_du']) }}</dd>
            </dl>
        </div>
    </section>
    <section>
        <h2>Trésorerie et fournisseurs</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>Reçu non déposé</dt><dd class="money">{{ \App\Support\Montant::afficher($s['non_depose']) }}</dd>
                <dt>Encaissé cette semaine</dt><dd class="money">{{ \App\Support\Montant::afficher($s['encaisse_semaine']) }}</dd>
                <dt>Semaine précédente</dt><dd class="money">{{ \App\Support\Montant::afficher($s['encaisse_semaine_precedente']) }}</dd>
                <dt>30 derniers jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['encaisse_30_jours']) }}</dd>
                <dt>Dettes fournisseurs</dt><dd class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_restant']) }}</dd>
                <dt>Dont en retard</dt><dd class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_retard']) }}</dd>
                <dt>Échéances proches</dt><dd class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_proche']) }}</dd>
            </dl>
        </div>
    </section>
</div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Commercial, opérations, stocks et résiliations</span><small>Indicateurs complémentaires</small></summary>
    <div class="ft-accordion-body-020h">
<div class="holding-sections">
    <section>
        <h2>Suivi des opérations</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>Clients</dt><dd>{{ $rapport['total']['compteurs']['clients'] }}</dd>
                <dt>Réclamations ouvertes</dt><dd>{{ $rapport['total']['compteurs']['reclamations_ouvertes'] }}</dd>
                <dt>Relances à effectuer</dt><dd>{{ $rapport['total']['compteurs']['relances_a_faire'] }}</dd>
                <dt>Promesses dépassées</dt><dd>{{ $rapport['total']['compteurs']['promesses_depassees'] }}</dd>
                <dt>Proformas validées {{ $annee }}</dt><dd>{{ $n['proformas_validees'] }}</dd>
                <dt>CA signé HT {{ $annee }}</dt><dd class="money">{{ \App\Support\Montant::afficher($n['ca_signe_ht']) }}</dd>
                <dt>Taux de recouvrement</dt><dd>{{ $n['taux_recouvrement'] === null ? 'Non calculable' : $n['taux_recouvrement'].' %' }}</dd>
            </dl>
        </div>
    </section>
    <section>
        <h2>Stock et résiliations</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>Stock valorisé (achat)</dt><dd class="money">{{ \App\Support\Montant::afficher($s['stock_valeur']) }}</dd>
                <dt>Articles sous seuil</dt><dd>{{ $rapport['total']['compteurs']['articles_sous_seuil'] }}</dd>
                <dt>Articles en rupture</dt><dd>{{ $rapport['total']['compteurs']['articles_rupture'] }}</dd>
                <dt>Articles sans prix d'achat</dt><dd>{{ $rapport['total']['compteurs']['articles_non_valorises'] }}</dd>
                <dt>Résiliations {{ $annee }}</dt><dd>{{ $rapport['total']['compteurs']['resiliations'] }}</dd>
                @foreach($rapport['total']['resiliations_trimestres'] as $trimestre => $nombre)
                    <dt>T{{ $trimestre }}</dt><dd>{{ $nombre }} résiliation(s)</dd>
                @endforeach
            </dl>
        </div>
    </section>
</div>
    </div>
</details>


<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Évolution mensuelle comparée — groupe</span><small>N / N-1</small></summary>
    <div class="ft-accordion-body-020h">
<p class="muted">Facturé TTC hors reprises et encaissé hors rejets, par date d'écriture. Années {{ $annee }} et {{ $annee - 1 }}.</p>
<div class="table-scroll holding-table">
    <table>
        <thead><tr><th>Mois</th><th class="money">Facturé {{ $annee }}</th><th class="money">Facturé {{ $annee - 1 }}</th><th class="money">Encaissé {{ $annee }}</th><th class="money">Encaissé {{ $annee - 1 }}</th></tr></thead>
        <tbody>
        @foreach($rapport['mensuel'] as $mois)
            <tr><td>{{ sprintf('%02d', $mois['mois']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['facture_n']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['facture_n1']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['encaisse_n']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['encaisse_n1']) }}</td></tr>
        @endforeach
        </tbody>
    </table>
</div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Méthodologie et limites des données</span><small>À consulter</small></summary>
    <div class="ft-accordion-body-020h">
<p class="muted holding-note">Données au {{ $rapport['date_situation'] }} : la balance âgée, les dettes fournisseurs, les stocks et le suivi sont des situations actuelles, non des photographies historiques de l'année filtrée. Les paiements fournisseurs sont cumulés par facture dans le schéma actuel ; leur évolution mensuelle n'est donc pas calculable de manière fiable. Les vues de recouvrement et de stock nécessitent encore validation métier. Le CA signé est exprimé hors taxe. Aucun montant fictif n'est ajouté pour les sociétés absentes.</p>
    </div>
</details>
@endsection
```

### FILE: tests/Unit/GraphiquesDecisionnels020JTest.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class GraphiquesDecisionnels020JTest extends TestCase
{
    private static function contenu(string $path): string
    {
        $file = dirname(__DIR__, 2).'/'.$path;
        self::assertFileExists($file);
        return (string) file_get_contents($file);
    }

    public function test_layout_charge_les_assets_locaux_sans_cdn(): void
    {
        $layout=self::contenu('resources/views/layouts/app.blade.php');
        self::assertStringContainsString('/css/fortitude020j.css', $layout);
        self::assertStringContainsString('/js/fortitude020j.js', $layout);
        self::assertStringNotContainsString('cdn.jsdelivr', $layout);
    }

    public function test_tableau_de_bord_protege_les_graphiques_financiers(): void
    {
        $vue=self::contenu('resources/views/dashboard.blade.php');
        $pos=strpos($vue, 'Graphiques020J::mensuelSociete');
        self::assertNotFalse($pos);
        $avant=substr($vue, max(0,$pos-500),500);
        self::assertStringContainsString('@if($indicateurs !== null)', $avant);
        self::assertStringContainsString('ft-chart-table-toggle-020j', $vue);
        self::assertStringContainsString('Montant::afficher', $vue);
    }

    public function test_requetes_filtrees_par_societe_et_droits(): void
    {
        $source=self::contenu('app/Support/Graphiques020J.php');
        self::assertStringContainsString('AccesComptable::voir($user)', $source);
        self::assertStringContainsString('SocieteActive::id($user)', $source);
        // \$id est un texte recherché dans le code source, pas une variable du test.
        self::assertSame(2, substr_count($source,"->where('societe_id', \$id)"));
        self::assertStringContainsString("->where('origine', 'facture')",$source);
        self::assertStringContainsString("->where('statut', '<>', 'rejete')",$source);
        self::assertSame(2,substr_count($source,"->groupByRaw('YEAR("));
    }

    public function test_vue_holding_reutilise_les_resultats_du_service(): void
    {
        $vue=self::contenu('resources/views/holding/index.blade.php');
        self::assertStringContainsString("$"."rapport['mensuel']",$vue);
        self::assertStringContainsString("$"."rapport['societes']",$vue);
        self::assertStringContainsString('retardsHolding020j',$vue);
        self::assertSame(3,substr_count($vue,'data-ft-chart-title='));
        self::assertSame(5,substr_count($vue,'holding-accordion-020i')); // Les cinq panneaux 020-I sont conservés.
        self::assertStringContainsString('Évolution mensuelle comparée', $vue);
    }

    public function test_graphiques_secondaires_replies_par_defaut(): void
    {
        $vue=self::contenu('resources/views/holding/index.blade.php');
        self::assertSame(2,substr_count($vue,'<details class="ft-accordion-020h ft-chart-fold-020j">'));
        self::assertStringNotContainsString('<details open', $vue);
        self::assertSame(2,substr_count($vue,'<table>'));
    }

    public function test_svg_sans_dependance_externe_et_chargement_progressif(): void
    {
        $js=self::contenu('public/js/fortitude020j.js');
        self::assertStringContainsString("closest('details:not([open])')",$js);
        self::assertStringContainsString("addEventListener('toggle'",$js);
        self::assertStringContainsString("createElementNS",$js);
        self::assertStringNotContainsString('fetch(', $js);
        self::assertStringNotContainsString('innerHTML', $js);
    }

    public function test_les_styles_ne_retouchent_pas_la_navigation(): void
    {
        $css=self::contenu('public/css/fortitude020j.css');
        self::assertStringContainsString('.ft-chart-card-020j', $css);
        self::assertStringNotContainsString('.sidebar', $css);
        self::assertStringNotContainsString('.top {', $css);
    }
}
```

### FILE: tests/Unit/HoldingGraphiques020JBTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\SeriesHolding020JB;
use PHPUnit\Framework\TestCase;

final class HoldingGraphiques020JBTest extends TestCase
{
    private static function rapport(): array
    {
        return [
            'mensuel' => [
                ['mois' => 1, 'facture_n' => '120000.33', 'facture_n1' => '100000.12'],
                ['mois' => 12, 'facture_n' => '0.00', 'facture_n1' => '11.59'],
            ],
            'societes' => [
                ['nom' => 'AEGIS', 'annuel' => [2026 => ['facture_ttc' => '99000.77']]],
                ['nom' => 'AURION', 'annuel' => [2026 => ['facture_ttc' => '21000.56']]],
            ],
            'total' => ['situation' => [
                'tranche_0_30' => '4200.00',
                'tranche_31_60' => '1300.21',
                'tranche_plus_60' => '500.67',
            ]],
        ];
    }

    public function test_les_series_mensuelles_sont_produites_et_precises(): void
    {
        $resultat = SeriesHolding020JB::depuisRapport(self::rapport(), 2026);
        self::assertSame([
            ['label' => '01', 'values' => ['120000.33', '100000.12']],
            ['label' => '12', 'values' => ['0.00', '11.59']],
        ], $resultat['mensuelHolding020j']);
    }

    public function test_les_series_par_societe_sont_derivees_du_rapport(): void
    {
        $resultat = SeriesHolding020JB::depuisRapport(self::rapport(), 2026);
        self::assertSame([
            ['label' => 'AEGIS', 'values' => ['99000.77']],
            ['label' => 'AURION', 'values' => ['21000.56']],
        ], $resultat['societesHolding020j']);
    }

    public function test_les_tranches_d_age_conservent_les_montants(): void
    {
        $resultat = SeriesHolding020JB::depuisRapport(self::rapport(), 2026);
        self::assertSame([
            ['label' => '0–30 j', 'values' => ['4200.00']],
            ['label' => '31–60 j', 'values' => ['1300.21']],
            ['label' => '+60 j', 'values' => ['500.67']],
        ], $resultat['retardsHolding020j']);
    }

    public function test_la_serie_est_vide_sans_lignes_mensuelles_ni_societes(): void
    {
        $rapport = self::rapport();
        $rapport['mensuel'] = [];
        $rapport['societes'] = [];
        $resultat = SeriesHolding020JB::depuisRapport($rapport, 2026);
        self::assertSame([], $resultat['mensuelHolding020j']);
        self::assertSame([], $resultat['societesHolding020j']);
        self::assertCount(3, $resultat['retardsHolding020j']);
    }

    public function test_le_controleur_transmet_les_series_a_blade(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/app/Http/Controllers/HoldingController.php');
        self::assertStringContainsString('SeriesHolding020JB::depuisRapport($rapport, $annee)', $source);
        self::assertStringContainsString("array_merge(compact('rapport', 'annee'), $".'series)', $source);
    }

    public function test_la_vue_n_initialise_plus_les_trois_series(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/holding/index.blade.php');
        self::assertStringNotContainsString('$mensuelHolding020j =', $source);
        self::assertStringNotContainsString('$societesHolding020j =', $source);
        self::assertStringNotContainsString('$retardsHolding020j =', $source);
        foreach (['mensuelHolding020j', 'societesHolding020j', 'retardsHolding020j'] as $nom) {
            self::assertStringContainsString('json_encode($'.$nom, $source);
        }
        self::assertSame(5, substr_count($source, 'holding-accordion-020i'));
    }

    public function test_pas_de_nouvelle_requete_ni_dependance_exterieure(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/SeriesHolding020JB.php');
        self::assertStringNotContainsString('DB::', $source);
        self::assertStringNotContainsString('Http::', $source);
        self::assertStringNotContainsString('Cache::', $source);
    }
}
```

### FILE: phpunit.fortitude020jb.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd" bootstrap="vendor/autoload.php" colors="true">
  <testsuites><testsuite name="Fortitude 020-JB — graphiques Holding et regression 020-J">
    <file>tests/Unit/GraphiquesDecisionnels020JTest.php</file>
    <file>tests/Unit/HoldingGraphiques020JBTest.php</file>
  </testsuite></testsuites>
</phpunit>
```

