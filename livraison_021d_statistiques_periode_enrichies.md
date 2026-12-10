# Fortitude — Livraison 021-D : Statistiques par période enrichies

Pré-requis : livraison 009 (statistiques historiques) et 021C-B validées. Le correctif remplace uniquement le contrôleur et la vue `statistiques.periode` et crée quatre fichiers. La route, le menu, la base et le service comptable historiques restent inchangés.

**Périmètre :** comparaison à durée strictement égale avec la période antérieure ; graphique mensuel CSS sans bibliothèque externe ; délais de règlements liés à une facture d'origine avec catégorie « sans rapprochement » ; évolution hebdomadaire, statuts, modes, comptes, cumuls ISO et contrôles de cohérence conservés dans des rubriques accessibles.

**Sécurité :** société active exclusivement définie côté serveur, même requête `ConsulterStatistiquesPeriodeRequest` autorisée `AccesComptable::voir`, données agrégées par société, autorisations et MFA héritées de la route existante. Le service 009 n'est pas modifié.

**Définitions :** recettes par date d'encaissement hors rejets ; facturation TTC brute par date de facture hors reprises Sage ; avoirs par date d'émission. Un délai paiement-facture ne mesure pas un retard d'échéance ; le paiement dont la facture ne peut être rapprochée est isolé. Les pourcentages sont uniquement présentatifs ; somme et écart comptables utilisent Brick\Math. Graphique 0→largeur nulle ; aucun chiffre confidentiel intégré.

**Installation** : `php apply_patch.php livraison_021d_statistiques_periode_enrichies.md` puis `php artisan optimize:clear` et `vendor\bin\phpunit -c phpunit.fortitude021d.xml`. Aucune migration. Vérifier `/statistiques-periode` et rapprocher les montants avec le module V2 009 sur des périodes choisies.

**Limites** : les règlements sans numéro de facture ou affectés à une reprise Sage restent en catégorie distincte ; aucune date de règlement fournisseur n'est déduite des montants cumulés. Le calcul par mois et la comparaison N-1 ne remplacent pas un lettrage comptable. Le contrôle strict des droits et chiffres en MySQL réel doit être effectué sur l'installation locale avant validation métier.

### FILE: app/Services/StatistiquesPeriode021D.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Complément lecture seule aux statistiques 009. Flux comptables sur leurs dates respectives.
 * Aucun paiement ne change d'exercice ; les délais sont analysés uniquement si la facture
 * d'origine est retrouvée par (societe_id, numero) et qu'elle n'est pas une reprise Sage.
 */
final class StatistiquesPeriode021D
{
    public function analyser(int $societe, array $rapport): array
    {
        $du = (string) $rapport['du'];
        $au = (string) $rapport['au'];
        $precedent = self::periodePrecedente($du, $au);

        $ancienne = [
            'encaisse' => $this->total(DB::table('encaissements')
                ->where('societe_id', $societe)
                ->where('statut', '<>', 'rejete')
                ->whereBetween('date_encaissement', [$precedent['du'], $precedent['au']]), 'montant'),
            'facture' => $this->total(DB::table('factures')
                ->where('societe_id', $societe)
                ->where('origine', 'facture')
                ->whereBetween('date_facture', [$precedent['du'], $precedent['au']]), 'montant_ht + tva'),
            'avoir' => $this->total(DB::table('avoirs')
                ->where('societe_id', $societe)
                ->whereBetween('date_avoir', [$precedent['du'], $precedent['au']]), 'montant'),
        ];

        // Calendrier complet, y compris les mois sans mouvement (zéro visible).
        $mois = [];
        $curseur = (new DateTimeImmutable($du, new DateTimeZone('UTC')))->modify('first day of this month');
        $dernierMois = (new DateTimeImmutable($au, new DateTimeZone('UTC')))->modify('first day of this month');
        while ($curseur <= $dernierMois) {
            $cle = $curseur->format('Y-m');
            $mois[$cle] = ['cle'=>$cle,'encaisse'=>'0.00','facture'=>'0.00','avoir'=>'0.00'];
            $curseur = $curseur->modify('+1 month');
        }
        // Agrégats mensuels SQL : ne jamais transférer la liste des écritures au navigateur.
        foreach (['encaisse' => ['encaissements','date_encaissement','montant'],
                  'facture' => ['factures','date_facture','montant_ht + tva'],
                  'avoir' => ['avoirs','date_avoir','montant']] as $type => [$table,$colonne,$expression]) {
            $q = DB::table($table)->where('societe_id', $societe)
                ->whereBetween($colonne, [$du,$au]);
            if ($type === 'encaisse') {
                $q->where('statut','<>','rejete');
            } elseif ($type === 'facture') {
                $q->where('origine','facture');
            }
            $lignes = $q->selectRaw("YEAR($colonne) AS annee, MONTH($colonne) AS mois")
                ->selectRaw("COALESCE(SUM($expression),0) AS total")
                ->groupByRaw("YEAR($colonne), MONTH($colonne)")->get();
            foreach ($lignes as $ligne) {
                $cle = sprintf('%04d-%02d', $ligne->annee, $ligne->mois);
                $mois[$cle] ??= ['cle'=>$cle, 'encaisse'=>'0.00','facture'=>'0.00','avoir'=>'0.00'];
                $mois[$cle][$type] = self::decimal($ligne->total);
            }
        }
        ksort($mois, SORT_STRING);

        // Un encaissement n'est joint qu'à une facture du même numéro ET de la même société.
        // UNIQUE(societe_id, numero) garantit l'absence de multiplication des règlements.
        $groupes = DB::table('encaissements as e')
            ->leftJoin('factures as f', static function ($join): void {
                $join->on('f.societe_id','=','e.societe_id')
                    ->on('f.numero','=','e.numero_facture')
                    ->where('f.origine','=','facture');
            })
            ->where('e.societe_id',$societe)
            ->whereBetween('e.date_encaissement',[$du,$au])
            ->where('e.statut','<>','rejete')
            ->selectRaw("CASE WHEN f.id IS NULL THEN 'sans_facture' "
                . "WHEN DATEDIFF(e.date_encaissement,f.date_facture) < 0 THEN 'avant_facture' "
                . "WHEN DATEDIFF(e.date_encaissement,f.date_facture) <= 30 THEN '0_30' "
                . "WHEN DATEDIFF(e.date_encaissement,f.date_facture) <= 60 THEN '31_60' "
                . "ELSE 'plus_60' END AS tranche")
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(e.montant),0) AS montant')
            ->groupBy('tranche')->get();
        $delais = [];
        foreach (['0_30','31_60','plus_60','avant_facture','sans_facture'] as $cle) {
            $delais[$cle] = ['cle'=>$cle,'nombre'=>0,'montant'=>'0.00'];
        }
        foreach ($groupes as $ligne) {
            if (isset($delais[$ligne->tranche])) {
                $delais[$ligne->tranche] = [
                    'cle'=>$ligne->tranche, 'nombre'=>(int)$ligne->nombre,
                    'montant'=>self::decimal($ligne->montant),
                ];
            }
        }

        return self::presenter($rapport, $ancienne, $precedent, array_values($mois), array_values($delais));
    }

    /** Conserve exactement le nombre de jours pour une comparaison équitable. */
    public static function periodePrecedente(string $du, string $au): array
    {
        $utc = new DateTimeZone('UTC');
        $debut = DateTimeImmutable::createFromFormat('!Y-m-d',$du,$utc);
        $fin = DateTimeImmutable::createFromFormat('!Y-m-d',$au,$utc);
        if (!$debut || !$fin || $debut->format('Y-m-d') !== $du || $fin->format('Y-m-d') !== $au || $fin < $debut) {
            throw new \InvalidArgumentException('Dates de comparaison invalides.');
        }
        $jours = (int) $debut->diff($fin)->days + 1;
        return [
            'du'=>$debut->modify("-$jours days")->format('Y-m-d'),
            'au'=>$debut->modify('-1 day')->format('Y-m-d'),
            'jours'=>$jours,
        ];
    }

    /** Les pourcentages sont uniquement indicatifs, jamais des montants comptables. */
    public static function variation(string $courant, string $ancien): ?float
    {
        $base=(float)$ancien;
        if (abs($base)<0.00000001) { return null; }
        return round(100.0 * ((float)$courant-$base) / abs($base), 1);
    }

    public static function decimal(mixed $valeur): string
    {
        return (string) BigDecimal::of((string)($valeur ?? '0'))->toScale(2);
    }

    public static function delta(string $courant, string $ancien): string
    {
        return (string) BigDecimal::of($courant)->minus($ancien)->toScale(2);
    }

    public static function addition(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale(2);
    }

    /** Recompose les éléments d'affichage sans changer le moteur comptable historique. */
    public static function presenter(array $rapport, array $ancienne, array $periode, array $mois, array $delais): array
    {
        $comparaison=[];
        foreach (['encaisse','facture','avoir'] as $cle) {
            $nouveau=self::decimal($rapport[$cle]['total']);
            $ancien=self::decimal($ancienne[$cle] ?? '0');
            $comparaison[$cle]=[
                'courant'=>$nouveau,'precedent'=>$ancien,
                'ecart'=>self::delta($nouveau,$ancien),
                'pourcentage'=>self::variation($nouveau,$ancien),
            ];
        }
        $semaines=[];
        $dernier=null;
        foreach ($rapport['semaines'] as $ligne) {
            $ligne['evolution_encaisse']= $dernier === null ? null : self::variation((string)$ligne['encaisse'],$dernier);
            $dernier=(string)$ligne['encaisse'];
            $semaines[]=$ligne;
        }
        $maximum=0.0;
        foreach ($mois as $ligne) {
            $maximum=max($maximum,(float)$ligne['encaisse'],(float)$ligne['facture']);
        }
        foreach ($mois as &$ligne) {
            $ligne['largeur_encaisse']=$maximum>0 ? round(100*(float)$ligne['encaisse']/$maximum,2) : 0;
            $ligne['largeur_facture']=$maximum>0 ? round(100*(float)$ligne['facture']/$maximum,2) : 0;
        }
        unset($ligne);
        $sommesMois=['encaisse'=>'0.00','facture'=>'0.00','avoir'=>'0.00'];
        foreach ($mois as $ligne) {
            foreach ($sommesMois as $cle => $valeur) {
                $sommesMois[$cle] = self::addition($valeur, $ligne[$cle]);
            }
        }
        $delaisTotal='0.00';
        foreach ($delais as $ligne) {
            $delaisTotal = self::addition($delaisTotal, $ligne['montant']);
        }
        $controles021d=[];
        foreach ($sommesMois as $cle=>$valeur) {
            $controles021d['ecart_mensuel_'.$cle] = self::delta($comparaison[$cle]['courant'],$valeur);
        }
        $controles021d['ecart_delais_encaisse'] = self::delta($comparaison['encaisse']['courant'],$delaisTotal);
        return compact('comparaison','periode','mois','delais','semaines','controles021d');
    }

    private function total($query, string $expression): string
    {
        return self::decimal($query->selectRaw("COALESCE(SUM($expression),0) AS total")->first()?->total);
    }
}
```

### FILE: app/Http/Controllers/StatistiquesPeriodeController.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ConsulterStatistiquesPeriodeRequest;
use App\Services\StatistiquesPeriode;
use App\Services\StatistiquesPeriode021D;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;

final class StatistiquesPeriodeController extends Controller
{
    public function __invoke(ConsulterStatistiquesPeriodeRequest $request, StatistiquesPeriode $service, StatistiquesPeriode021D $complement): View
    {
        $donnees = $request->validated();
        $societeId = SocieteActive::id($request->user());
        $rapport = $service->calculer($societeId, (string)$donnees['du'], (string)$donnees['au']);
        $analyse021d = $complement->analyser($societeId, $rapport);

        return view('statistiques.periode', compact('rapport','analyse021d'));
    }
}
```

### FILE: resources/views/statistiques/periode.blade.php | MODE: replace
```php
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
    @php($cmp=$analyse021d['comparaison'][$cle])
    <article class="s021d-kpi">
        <span>{{ $libelle }}</span><strong>{{ $argent($cmp['courant']) }}</strong>
        <small>{{ $rapport[$cle]['nombre'] }} écriture(s) · période sélectionnée</small>
        <small class="s021d-delta">Écart période précédente : {{ $argent($cmp['ecart']) }}
          @if($cmp['pourcentage'] !== null) ({{ $cmp['pourcentage'] > 0 ? '+' : '' }}{{ number_format($cmp['pourcentage'],1,',',' ') }} %)
          @else (base précédente nulle) @endif</small>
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
            @php($ecart=$analyse021d['controles021d'][$code])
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

### FILE: public/css/fortitude021d.css | MODE: create
```css
.s021d-page{max-width:1380px;margin:auto;color:#263344}.s021d-header{display:flex;justify-content:space-between;gap:24px;align-items:center;margin:0 0 18px}.s021d-header h1{font-size:clamp(1.4rem,2.1vw,1.95rem);letter-spacing:-.025em;margin:4px 0}.s021d-header p{margin:0;color:#69717c}.s021d-header a{font-size:.9rem;color:var(--brand-ink,#22364b);text-decoration:underline;text-underline-offset:3px}.s021d-eyebrow{font-size:.72rem!important;font-weight:700;letter-spacing:.11em}.s021d-filters{display:flex;align-items:flex-end;flex-wrap:wrap;gap:12px;padding:15px;background:#fffefa;border:1px solid #e2dfd8;border-radius:10px;margin-bottom:14px}.s021d-filters label{display:flex;flex-direction:column;gap:5px;font-size:.82rem;font-weight:600}.s021d-filters input{height:40px;min-width:170px;padding:6px 10px;border:1px solid #d5d9df;border-radius:6px;background:#fff}.s021d-filters button{height:40px;padding:0 18px;border:0;border-radius:6px;background:var(--brand-ink,#23344a);color:white;cursor:pointer}.s021d-filters small{font-size:.8rem;color:#68717e}.s021d-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px}.s021d-kpi{background:#fffefa;border:1px solid #e2dfd8;border-radius:10px;padding:16px;display:flex;flex-direction:column;gap:8px;min-width:0}.s021d-kpi>span{font-size:.8rem;color:#627083;font-weight:600}.s021d-kpi>strong{font-size:clamp(1.1rem,1.6vw,1.5rem);letter-spacing:-.035em;overflow-wrap:anywhere}.s021d-kpi small{font-size:.75rem;color:#6d7580}.s021d-kpi .s021d-delta{color:#3c4a59}.s021d-note{font-size:.81rem;color:#68717e;line-height:1.6;margin:12px 0 16px}.s021d-section{margin:12px 0;background:#fffefa;border:1px solid #e2dfd8;border-radius:10px;overflow:hidden}.s021d-section summary{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:16px 18px;cursor:pointer;list-style:none;font-weight:650;color:#273748}.s021d-section summary::-webkit-details-marker{display:none}.s021d-section summary:after{content:'+';font-size:1.3rem;font-weight:400;color:#64717d}.s021d-section[open] summary:after{content:'−'}.s021d-section summary small{font-weight:400;color:#67717c;font-size:.79rem;margin-left:auto;text-align:right}.s021d-section[open] summary{border-bottom:1px solid #ece9e4}.s021d-body{padding:18px}.s021d-body h3{font-size:.95rem;margin:22px 0 10px}.s021d-table-wrap{overflow-x:auto;width:100%}.s021d-table-wrap table{width:100%;border-collapse:collapse;font-size:.83rem;white-space:nowrap}.s021d-table-wrap td,.s021d-table-wrap th{padding:10px 9px;border-bottom:1px solid #f0ede8;text-align:left}.s021d-table-wrap thead th{font-weight:600;background:#f7f5f1;color:#4c5a66}.s021d-table-wrap .s021d-num{text-align:right;font-variant-numeric:tabular-nums}.s021d-ok{color:#267047}.s021d-error{color:#ad3030;font-size:.83rem}.s021d-legend{display:flex;gap:20px;font-size:.78rem;color:#4b5a66;margin-bottom:16px}.s021d-key{display:inline-block;width:10px;height:10px;border-radius:2px;margin-right:5px}.s021d-key-bill,.s021d-bar-bill{background:#445974}.s021d-key-pay,.s021d-bar-pay{background:#a26e62}.s021d-months{display:grid;gap:9px;max-width:800px;margin-bottom:18px}.s021d-month{display:grid;grid-template-columns:72px minmax(0,1fr);align-items:center;gap:12px;font-size:.78rem;font-variant-numeric:tabular-nums}.s021d-tracks{display:grid;gap:3px}.s021d-track{height:9px;border-radius:2px;background:#f2f1ee;overflow:hidden}.s021d-bar{display:block;height:100%;min-width:0;border-radius:2px}.s021d-section summary:focus-visible,.s021d-filters button:focus-visible{outline:2px solid #23344a;outline-offset:3px}@media(max-width:1000px){.s021d-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:630px){.s021d-header{flex-direction:column;align-items:flex-start}.s021d-kpis{grid-template-columns:1fr}.s021d-section summary{flex-wrap:wrap}.s021d-section summary small{margin-left:0;text-align:left}.s021d-month{grid-template-columns:63px minmax(0,1fr)}}
```

### FILE: tests/Unit/StatistiquesPeriode021DTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\StatistiquesPeriode021D;
use PHPUnit\Framework\TestCase;

final class StatistiquesPeriode021DTest extends TestCase
{
    public function test_comparaison_dates_inclusives_sur_deux_annees(): void
    {
        self::assertSame(['du'=>'2025-12-28','au'=>'2025-12-31','jours'=>4],
            StatistiquesPeriode021D::periodePrecedente('2026-01-01','2026-01-04'));
    }

    public function test_refuse_periods_invalides(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StatistiquesPeriode021D::periodePrecedente('2026-02-30','2026-03-02');
    }

    public function test_refuse_periode_inverse(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        StatistiquesPeriode021D::periodePrecedente('2026-05-08','2026-05-01');
    }

    public function test_variation_sans_division_par_zero(): void
    {
        self::assertNull(StatistiquesPeriode021D::variation('100.00','0.00'));
        self::assertSame(25.0, StatistiquesPeriode021D::variation('125.00','100.00'));
        self::assertSame(-50.0, StatistiquesPeriode021D::variation('50.00','100.00'));
    }

    public function test_delta_avec_arithmetique_decimale_exacte(): void
    {
        self::assertSame('0.10',StatistiquesPeriode021D::delta('0.30','0.20'));
        self::assertSame('-900.00',StatistiquesPeriode021D::delta('100.00','1000.00'));
    }

    public function test_presenter_conserve_toutes_les_semaines_et_leur_cumul(): void
    {
        $r=['encaisse'=>['total'=>'150.00'],'facture'=>['total'=>'300.00'],'avoir'=>['total'=>'20.00'],
            'semaines'=>[
                ['cle'=>'202601','encaisse'=>'100.00','cumul_encaisse'=>'100.00'],
                ['cle'=>'202602','encaisse'=>'50.00','cumul_encaisse'=>'150.00']]];
        $vue=StatistiquesPeriode021D::presenter($r,['encaisse'=>'200.00','facture'=>'0','avoir'=>'0'],
            ['du'=>'2025-12-18','au'=>'2025-12-31','jours'=>14],
            [['cle'=>'2026-01','encaisse'=>'150.00','facture'=>'300.00','avoir'=>'20.00']], []);
        self::assertCount(2,$vue['semaines']);
        self::assertSame('150.00',$vue['semaines'][1]['cumul_encaisse']);
        self::assertSame(-50.0,$vue['semaines'][1]['evolution_encaisse']);
        self::assertSame('-50.00',$vue['comparaison']['encaisse']['ecart']);
        self::assertSame(50.0,$vue['mois'][0]['largeur_encaisse']);
        self::assertSame(100.0,$vue['mois'][0]['largeur_facture']);
        self::assertSame('0.00',$vue['controles021d']['ecart_mensuel_encaisse']);
        self::assertSame('150.00',$vue['controles021d']['ecart_delais_encaisse']);
    }

    public function test_requetes_limitees_a_la_societe_et_aux_periodes(): void
    {
        $s=file_get_contents(__DIR__.'/../../app/Services/StatistiquesPeriode021D.php');
        self::assertGreaterThanOrEqual(4,substr_count($s,"->where('societe_id', $".'societe)'));
        self::assertStringContainsString("->where('e.societe_id',$".'societe)', $s);
        self::assertStringContainsString("->on('f.societe_id','=','e.societe_id')",$s);
        self::assertStringContainsString("->where('e.statut','<>','rejete')",$s);
        self::assertStringContainsString("->where('f.origine','=','facture')",$s);
    }

    public function test_page_preserve_stats_et_controles_historique(): void
    {
        $v=file_get_contents(__DIR__.'/../../resources/views/statistiques/periode.blade.php');
        foreach (['statuts','modes','comptes','controle','cumul_encaisse','evolution_encaisse','delais'] as $f) {
            self::assertStringContainsString($f,$v);
        }
        self::assertGreaterThanOrEqual(5,substr_count($v,'<details'));
    }

    public function test_controller_conserve_request_et_societe_active(): void
    {
        $c=file_get_contents(__DIR__.'/../../app/Http/Controllers/StatistiquesPeriodeController.php');
        self::assertStringContainsString('ConsulterStatistiquesPeriodeRequest',$c);
        self::assertStringContainsString('SocieteActive::id($request->user())',$c);
        self::assertStringContainsString('$service->calculer($societeId',$c);
        self::assertStringContainsString('$complement->analyser($societeId',$c);
    }

    public function test_classement_et_reprises_sage_ne_sont_pas_confondus(): void
    {
        $s=file_get_contents(__DIR__.'/../../app/Services/StatistiquesPeriode021D.php');
        self::assertStringContainsString("->where('origine','facture')",$s);
        self::assertStringContainsString('sans_facture',$s);
        self::assertStringContainsString('avant_facture',$s);
        self::assertStringContainsString('DATEDIFF(e.date_encaissement,f.date_facture)',$s);
    }
}
```

### FILE: phpunit.fortitude021d.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 021-D — statistiques par période"><file>tests/Unit/StatistiquesPeriode021DTest.php</file></testsuite></testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
```
