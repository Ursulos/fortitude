# Fortitude — Livraison 021-I : Stock, installations et retours de résiliation

**Compatibilité :** Fortitude jusqu’à 021-H, Laravel 13, PHP 8.3, MySQL 8. La migration est additive.

**Précaution :** une résiliation n’augmente le stock que lors du retour physique documenté. Suivre le guide avant migration de `fortitude`.

### FILE: database/migrations/2026_11_01_021900_etendre_mouvements_stock_021i.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Complète les tables V2 existantes : pas de stock parallèle et aucune écriture historique effacée.
        Schema::table('articles', static function (Blueprint $t): void {
            $t->boolean('suivi_serie_021i')->default(false);
        });
        Schema::table('mouvements_stock', static function (Blueprint $t): void {
            $t->unsignedBigInteger('site_client_id_021i')->nullable();
            $t->unsignedBigInteger('resiliation_id_021i')->nullable();
            $t->uuid('operation_uuid_021i')->nullable();
            $t->index(['societe_id','article_id','client_id','site_client_id_021i'], 'ix_021i_installations');
            $t->index(['societe_id','article_id','numero_serie'], 'ix_021i_series');
            $t->index(['societe_id','resiliation_id_021i'], 'ix_021i_resiliation');
            $t->unique(['societe_id','operation_uuid_021i'], 'uq_021i_operation');
            $t->foreign(['societe_id','site_client_id_021i'], 'fk_021i_site_societe')
                ->references(['societe_id','id'])->on('sites_clients');
            $t->foreign('resiliation_id_021i','fk_021i_resiliation')
                ->references('id')->on('resiliations');
        });
    }

    public function down(): void
    {
        Schema::table('mouvements_stock', static function (Blueprint $t): void {
            $t->dropForeign('fk_021i_site_societe');
            $t->dropForeign('fk_021i_resiliation');
            $t->dropUnique('uq_021i_operation');
            $t->dropIndex('ix_021i_installations');
            $t->dropIndex('ix_021i_series');
            $t->dropIndex('ix_021i_resiliation');
            $t->dropColumn(['site_client_id_021i','resiliation_id_021i','operation_uuid_021i']);
        });
        Schema::table('articles', static function (Blueprint $t): void {
            $t->dropColumn('suivi_serie_021i');
        });
    }
};
```

### FILE: app/Support/AccesStock021I.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Lecture groupe sans droit d'écriture ; isolation par société active. */
final class AccesStock021I
{
    public static function voir(User $user): bool
    {
        if (! $user->actif) { return false; }
        if (in_array((string)$user->acces_groupe, ['lecture','complet'], true)) { return true; }
        return self::membre($user, ['direction','stock','comptable','commercial','recouvrement','lecteur']);
    }

    public static function ecrire(User $user): bool
    {
        if (! $user->actif || $user->acces_groupe === 'lecture') { return false; }
        if ($user->acces_groupe === 'complet') { return true; }
        return self::membre($user, ['direction','stock']);
    }

    private static function membre(User $user, array $roles): bool
    {
        return DB::table('user_societes')->where('societe_id', SocieteActive::id($user))
            ->where('user_id', $user->id)->whereIn('role', $roles)->exists();
    }
}
```

### FILE: app/Services/StockMateriel021I.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Un seul journal de mouvements V2 fait foi : les installations diminuent le dépôt
 * et augmentent le parc client ; les retours de résiliation font l'inverse.
 * Les écritures sont append-only ; un ajustement documenté corrige une erreur.
 */
final class StockMateriel021I
{
    public const ENTREES = ['entree_achat','entree_retour_resiliation','entree_ajustement','entree_retour_sav'];
    public const SORTIES = ['sortie_installation','sortie_sav','sortie_perte_casse','sortie_ajustement'];
    public const LIBELLES = [
        'entree_achat'=>'Entrée achat',
        'sortie_installation'=>'Installation chez un client',
        'entree_retour_resiliation'=>'Retour après résiliation / retrait',
        'sortie_sav'=>'Sortie SAV / remplacement',
        'entree_retour_sav'=>'Retour SAV au dépôt',
        'sortie_perte_casse'=>'Perte ou casse',
        'entree_ajustement'=>'Ajustement positif d’inventaire',
        'sortie_ajustement'=>'Ajustement négatif d’inventaire',
    ];

    private static function nombre(string|int|float|null $n): BigDecimal
    {
        return BigDecimal::of((string)($n ?? '0'))->toScale(2);
    }

    private static function erreur(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => $message]);
    }

    /** Le stock est calculé par article, jamais stocké comme compteur mutable. */
    private function stock(int $societe,int $article,?string $numeroSerie=null): BigDecimal
    {
        $q=DB::table('mouvements_stock')->where('societe_id',$societe)->where('article_id',$article);
        if ($numeroSerie !== null) { $q->where('numero_serie',$numeroSerie); }
        $val=$q->selectRaw("COALESCE(SUM(CASE WHEN type LIKE 'entree_%' THEN quantite ELSE -quantite END),0) AS total")->value('total');
        return self::nombre($val);
    }

    private function installe(int $societe,int $article,int $client,?int $site,?string $serie): BigDecimal
    {
        $q=DB::table('mouvements_stock')->where('societe_id',$societe)
            ->where('article_id',$article)->where('client_id',$client)
            ->whereIn('type',['sortie_installation','entree_retour_resiliation']);
        $site===null ? $q->whereNull('site_client_id_021i') : $q->where('site_client_id_021i',$site);
        if ($serie!==null) { $q->where('numero_serie',$serie); }
        return self::nombre($q->selectRaw("COALESCE(SUM(CASE WHEN type = 'sortie_installation' THEN quantite ELSE -quantite END),0) AS total")->value('total'));
    }

    /** Validation et insertion atomiques, avec verrou sur l'article pour sérialiser les sorties concurrentes. */
    public function mouvement(int $societe, array $d, ?int $user): int
    {
        return DB::transaction(function () use ($societe,$d,$user): int {
            $a=DB::table('articles')->where('societe_id',$societe)->where('id',$d['article_id'])->lockForUpdate()->first();
            if (!$a || !$a->actif) { self::erreur('article_id','Article absent ou inactif dans cette société.'); }
            $type=(string)$d['type'];
            if (!isset(self::LIBELLES[$type])) { self::erreur('type','Type de mouvement inconnu.'); }
            $q=self::nombre($d['quantite']);
            if ($q->isLessThanOrEqualTo(BigDecimal::zero())) { self::erreur('quantite','La quantité doit être strictement positive.'); }
            $date=(string)$d['date_mouvement'];
            // Les écritures chronologiques évitent les soldes négatifs cachés dans le passé.
            $dernier=DB::table('mouvements_stock')->where('societe_id',$societe)->where('article_id',$a->id)->max('date_mouvement');
            if ($dernier && $date < (string)$dernier) { self::erreur('date_mouvement','Date antérieure au dernier mouvement de cet article ; utiliser une correction datée.'); }
            $client=isset($d['client_id']) ? (int)$d['client_id'] : null;
            $site=isset($d['site_client_id_021i']) ? (int)$d['site_client_id_021i'] : null;
            $resiliation=isset($d['resiliation_id_021i']) ? (int)$d['resiliation_id_021i'] : null;
            $serie=trim((string)($d['numero_serie']??''));
            $serie=$serie!=='' ? $serie : null;
            $associeClient=in_array($type,['sortie_installation','entree_retour_resiliation'],true);
            if ($associeClient && $client===null) { self::erreur('client_id','Client obligatoire pour une installation ou un retour de résiliation.'); }
            if (!$associeClient && ($client!==null || $site!==null || $resiliation!==null)) {
                self::erreur('client_id','Ce mouvement de dépôt ne peut pas être rattaché à un client, site ou dossier de résiliation.');
            }
            if ($client!==null && !DB::table('clients')->where('societe_id',$societe)->where('id',$client)->exists()) {
                self::erreur('client_id','Client inconnu pour cette société.');
            }
            if ($site!==null && !DB::table('sites_clients')->where('societe_id',$societe)->where('client_id',$client)->where('id',$site)->exists()) {
                self::erreur('site_client_id_021i','Le site ne correspond pas au client sélectionné.');
            }
            if ($resiliation!==null) {
                if ($type!=='entree_retour_resiliation') { self::erreur('resiliation_id_021i','Référence de résiliation réservée aux retours.'); }
                $r=DB::table('resiliations')->where('societe_id',$societe)->where('client_id',$client)->where('id',$resiliation)->first();
                if (!$r || !in_array($r->nature,['resiliation','retrait'],true) || $date < $r->date_resiliation) {
                    self::erreur('resiliation_id_021i','Résiliation/retrait introuvable, d’un autre client ou postérieur au retour.');
                }
            }
            if ((bool)$a->suivi_serie_021i && $serie===null) { self::erreur('numero_serie','Numéro de série obligatoire pour cet article.'); }
            if ($serie!==null && !$q->isEqualTo(BigDecimal::one())) { self::erreur('quantite','Un mouvement avec numéro de série doit porter sur une seule unité.'); }
            $stock=$this->stock($societe,(int)$a->id);
            if (in_array($type,self::SORTIES,true) && $stock->isLessThan($q)) {
                self::erreur('quantite','Stock insuffisant : sortie impossible.');
            }
            if ($type==='entree_retour_resiliation' && $this->installe($societe,(int)$a->id,(int)$client,$site,$serie)->isLessThan($q)) {
                self::erreur('quantite','Retour impossible : quantité supérieure au matériel installé chez ce client et ce site.');
            }
            if ($serie!==null) {
                $soldeSerie=$this->stock($societe,(int)$a->id,$serie);
                if (in_array($type,self::SORTIES,true) && $soldeSerie->isLessThan(BigDecimal::one())) {
                    self::erreur('numero_serie','Cette série n’est pas disponible au dépôt.');
                }
                if (in_array($type,self::ENTREES,true) && $soldeSerie->isGreaterThanOrEqualTo(BigDecimal::one())) {
                    self::erreur('numero_serie','Cette série est déjà présente au dépôt.');
                }
                // Une série déjà installée ne peut pas être réintroduite par un faux achat
                // ou un ajustement : seul le retour physique du client autorise son entrée.
                if (in_array($type,['sortie_installation','entree_achat','entree_ajustement','entree_retour_sav'],true)) {
                    $ailleurs=DB::table('mouvements_stock')->where('societe_id',$societe)->where('article_id',$a->id)
                        ->where('numero_serie',$serie)->whereIn('type',['sortie_installation','entree_retour_resiliation'])
                        ->selectRaw("COALESCE(SUM(CASE WHEN type='sortie_installation' THEN quantite ELSE -quantite END),0) AS total")->value('total');
                    if (self::nombre($ailleurs)->isGreaterThan(BigDecimal::zero())) { self::erreur('numero_serie','Cette série est encore affectée à un client : retour physique obligatoire avant toute nouvelle affectation.'); }
                }
            }
            if (DB::table('mouvements_stock')->where('societe_id',$societe)
                ->where('operation_uuid_021i',$d['operation_uuid_021i'])->exists()) {
                self::erreur('operation_uuid_021i','Ce mouvement a déjà été enregistré. Actualisez le formulaire avant un nouvel envoi.');
            }
            $id=(int)DB::table('mouvements_stock')->insertGetId([
                'societe_id'=>$societe,'date_mouvement'=>$date,'article_id'=>$a->id,
                'type'=>$type,'quantite'=>(string)$q,'client_id'=>$client,
                'site_client_id_021i'=>$site,'resiliation_id_021i'=>$resiliation,
                'numero_serie'=>$serie,'reference_document'=>$d['reference_document']??null,
                'observations'=>$d['observations']??null,'operation_uuid_021i'=>$d['operation_uuid_021i'],
                'created_by'=>$user,
            ]);
            DB::table('audit_log')->insert([
                'societe_id'=>$societe,'user_id'=>$user,'table_name'=>'mouvements_stock',
                'row_id'=>$id,'action'=>'create','avant'=>null,'apres'=>json_encode([
                    'type'=>$type,'article_id'=>$a->id,'client_id'=>$client,'site_client_id_021i'=>$site,
                    'resiliation_id_021i'=>$resiliation,'quantite'=>(string)$q,'numero_serie'=>$serie,
                    'reference_document'=>$d['reference_document']??null,
                ], JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            ]);
            return $id;
        },3);
    }

    public function inventaire(int $societe,?string $au=null): \Illuminate\Support\Collection
    {
        return DB::table('articles as a')
            ->leftJoin('mouvements_stock as m',static function($j) use ($au):void {
                $j->on('m.article_id','=','a.id')->on('m.societe_id','=','a.societe_id');
                if ($au!==null) { $j->where('m.date_mouvement','<=',$au); }
            })
            ->where('a.societe_id',$societe)
            ->select(['a.id','a.reference','a.designation','a.categorie','a.unite','a.seuil_alerte','a.prix_achat','a.actif','a.suivi_serie_021i'])
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type LIKE 'entree_%' THEN m.quantite ELSE 0 END),0) AS entrees")
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type LIKE 'sortie_%' THEN m.quantite ELSE 0 END),0) AS sorties")
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type LIKE 'entree_%' THEN m.quantite WHEN m.type LIKE 'sortie_%' THEN -m.quantite ELSE 0 END),0) AS disponible")
            ->groupBy('a.id','a.reference','a.designation','a.categorie','a.unite','a.seuil_alerte','a.prix_achat','a.actif','a.suivi_serie_021i')
            ->orderBy('a.designation')->get();
    }

    public function materielClients(int $societe,?int $client=null): \Illuminate\Support\Collection
    {
        $q=DB::table('mouvements_stock as m')
            ->join('articles as a',static function($j):void { $j->on('a.id','=','m.article_id')->on('a.societe_id','=','m.societe_id'); })
            ->join('clients as c',static function($j):void { $j->on('c.id','=','m.client_id')->on('c.societe_id','=','m.societe_id'); })
            ->leftJoin('sites_clients as s',static function($j):void { $j->on('s.id','=','m.site_client_id_021i')->on('s.societe_id','=','m.societe_id'); })
            ->where('m.societe_id',$societe)->whereIn('m.type',['sortie_installation','entree_retour_resiliation']);
        if($client!==null) { $q->where('m.client_id',$client); }
        return $q->select(['m.article_id','m.client_id','m.site_client_id_021i','a.reference','a.designation','c.code as client_code','c.nom as client_nom','s.nom as site_nom'])
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type='sortie_installation' THEN m.quantite ELSE -m.quantite END),0) AS installe")
            ->groupBy('m.article_id','m.client_id','m.site_client_id_021i','a.reference','a.designation','c.code','c.nom','s.nom')
            ->havingRaw('installe > 0')->orderBy('c.nom')->orderBy('a.designation')->get();
    }

    public function seriesInstallees(int $societe,?int $client=null): \Illuminate\Support\Collection
    {
        $q=DB::table('mouvements_stock as m')->join('articles as a',static function($j):void {
            $j->on('a.id','=','m.article_id')->on('a.societe_id','=','m.societe_id');
        })->where('m.societe_id',$societe)->whereIn('m.type',['sortie_installation','entree_retour_resiliation'])
            ->whereNotNull('m.numero_serie');
        if($client!==null) { $q->where('m.client_id',$client); }
        return $q->select(['m.article_id','m.client_id','m.site_client_id_021i','m.numero_serie','a.designation'])
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type='sortie_installation' THEN m.quantite ELSE -m.quantite END),0) AS solde")
            ->groupBy('m.article_id','m.client_id','m.site_client_id_021i','m.numero_serie','a.designation')
            ->havingRaw('solde > 0')->orderBy('a.designation')->get();
    }
}
```

### FILE: app/Http/Controllers/StockMateriel021IController.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\StockMateriel021I;
use App\Support\AccesStock021I;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class StockMateriel021IController extends Controller
{
    private function societe(Request $request,bool $ecrire=false): int
    {
        abort_unless($ecrire ? AccesStock021I::ecrire($request->user()) : AccesStock021I::voir($request->user()),403);
        return SocieteActive::id($request->user());
    }

    public function index(Request $request,StockMateriel021I $service): View
    {
        $societe=$this->societe($request);
        $filtres=$request->validate([
            'client'=>['nullable','integer','min:1'],
            'au'=>['nullable','date_format:Y-m-d','before_or_equal:today'],
        ]);
        $client=isset($filtres['client']) ? (int)$filtres['client'] : null;
        if($client!==null) { abort_unless(DB::table('clients')->where('societe_id',$societe)->where('id',$client)->exists(),404); }
        $inventaire=$service->inventaire($societe,$filtres['au']??null);
        $installations=$service->materielClients($societe,$client);
        $series=$service->seriesInstallees($societe,$client);
        $mouvements=DB::table('mouvements_stock as m')
            ->join('articles as a',static function($j):void {$j->on('a.id','=','m.article_id')->on('a.societe_id','=','m.societe_id');})
            ->leftJoin('clients as c',static function($j):void {$j->on('c.id','=','m.client_id')->on('c.societe_id','=','m.societe_id');})
            ->where('m.societe_id',$societe)
            ->select('m.*','a.reference as article_reference','a.designation as article_designation','c.nom as client_nom')
            ->orderByDesc('m.date_mouvement')->orderByDesc('m.id')->paginate(20)->withQueryString();
        $clients=DB::table('clients')->where('societe_id',$societe)->orderBy('nom')->get(['id','code','nom']);
        $sites=DB::table('sites_clients')->where('societe_id',$societe)->orderBy('nom')->get(['id','client_id','code','nom']);
        $resiliations=DB::table('resiliations')->where('societe_id',$societe)
            ->whereIn('nature',['resiliation','retrait'])->orderByDesc('date_resiliation')->limit(100)
            ->get(['id','client_id','date_resiliation','nature']);
        $peutEcrire=AccesStock021I::ecrire($request->user());
        $alertes=$inventaire->filter(static fn($a)=>(float)$a->disponible <= (float)($a->seuil_alerte??-1))->count();
        return view('stock021i.index',compact('inventaire','installations','series','mouvements','clients','sites','resiliations','client','filtres','alertes','peutEcrire'));
    }

    public function client(Request $request,int $client,StockMateriel021I $service): View
    {
        $societe=$this->societe($request);
        $fiche=DB::table('clients')->where('societe_id',$societe)->where('id',$client)->first();
        abort_unless($fiche!==null,404);
        $installations=$service->materielClients($societe,$client);
        $series=$service->seriesInstallees($societe,$client);
        $historique=DB::table('mouvements_stock as m')->join('articles as a',static function($j):void {
            $j->on('a.id','=','m.article_id')->on('a.societe_id','=','m.societe_id');
        })->where('m.societe_id',$societe)->where('m.client_id',$client)
            ->select('m.*','a.reference as article_reference','a.designation as article_designation')
            ->orderByDesc('m.date_mouvement')->orderByDesc('m.id')->paginate(20);
        return view('stock021i.client',compact('fiche','installations','series','historique'));
    }

    public function article(Request $request): RedirectResponse
    {
        $societe=$this->societe($request,true);
        $d=$request->validate([
            'reference'=>['required','string','max:40',Rule::unique('articles','reference')->where('societe_id',$societe)],
            'designation'=>['required','string','max:200'],
            'categorie'=>['nullable','string','max:100'],
            'unite'=>['nullable','string','max:20'],
            'seuil_alerte'=>['nullable','integer','min:0','max:100000000'],
            'prix_achat'=>['nullable','numeric','decimal:0,2','min:0','max:9999999999999.99'],
            'suivi_serie_021i'=>['required','boolean'],
        ]);
        DB::transaction(function () use ($societe,$d,$request):void {
            $id=DB::table('articles')->insertGetId(['societe_id'=>$societe,'actif'=>1]+$d);
            DB::table('audit_log')->insert(['societe_id'=>$societe,'user_id'=>$request->user()->id,
                'table_name'=>'articles','row_id'=>$id,'action'=>'create','avant'=>null,
                'apres'=>json_encode(['reference'=>$d['reference'],'designation'=>$d['designation']],JSON_UNESCAPED_UNICODE)]);
        });
        return redirect()->route('stock021i.index')->with('succes','Article créé pour la société active.');
    }

    public function modifierArticle(Request $request,int $article,StockMateriel021I $service): RedirectResponse
    {
        $societe=$this->societe($request,true);
        $d=$request->validate([
            'designation'=>['required','string','max:200'],
            'categorie'=>['nullable','string','max:100'],
            'unite'=>['nullable','string','max:20'],
            'seuil_alerte'=>['nullable','integer','min:0','max:100000000'],
            'prix_achat'=>['nullable','numeric','decimal:0,2','min:0','max:9999999999999.99'],
            'actif'=>['required','boolean'],
            'suivi_serie_021i'=>['required','boolean'],
        ]);
        DB::transaction(function () use ($societe,$article,$d,$request,$service):void {
            $a=DB::table('articles')->where('societe_id',$societe)->where('id',$article)->lockForUpdate()->first();
            abort_unless($a!==null,404);
            $mouvements=DB::table('mouvements_stock')->where('societe_id',$societe)->where('article_id',$article)->exists();
            if ($mouvements && (bool)$a->suivi_serie_021i !== (bool)$d['suivi_serie_021i']) {
                throw ValidationException::withMessages(['suivi_serie_021i'=>'Le suivi des séries ne peut pas être modifié après le premier mouvement.']);
            }
            if (!(bool)$d['actif']) {
                $ligne=$service->inventaire($societe)->firstWhere('id',$article);
                $installe=$service->materielClients($societe)->where('article_id',$article)->sum('installe');
                if ($ligne && ((float)$ligne->disponible>0 || (float)$installe>0)) {
                    throw ValidationException::withMessages(['actif'=>'Article encore en dépôt ou installé chez des clients : désactivation refusée.']);
                }
            }
            DB::table('articles')->where('societe_id',$societe)->where('id',$article)->update($d);
            DB::table('audit_log')->insert(['societe_id'=>$societe,'user_id'=>$request->user()->id,
                'table_name'=>'articles','row_id'=>$article,'action'=>'update',
                'avant'=>json_encode((array)$a,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                'apres'=>json_encode($d,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        });
        return back()->with('succes','Article mis à jour.');
    }

    public function mouvement(Request $request,StockMateriel021I $service): RedirectResponse
    {
        $societe=$this->societe($request,true);
        $d=$request->validate([
            'article_id'=>['required','integer','min:1'],
            'date_mouvement'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'type'=>['required',Rule::in(array_keys(StockMateriel021I::LIBELLES))],
            'quantite'=>['required','numeric','decimal:0,2','gt:0','max:9999999999.99'],
            'client_id'=>['nullable','integer','min:1'],
            'site_client_id_021i'=>['nullable','integer','min:1'],
            'resiliation_id_021i'=>['nullable','integer','min:1'],
            'numero_serie'=>['nullable','string','max:80'],
            'reference_document'=>['required','string','max:80'],
            'observations'=>['nullable','string','max:2000'],
            'operation_uuid_021i'=>['required','uuid'],
        ]);
        $service->mouvement($societe,$d,(int)$request->user()->id);
        return redirect()->route('stock021i.index')->with('succes','Mouvement enregistré ; les soldes du dépôt et du client sont actualisés.');
    }
}
```

### FILE: resources/views/stock021i/index.blade.php | MODE: create
```php
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021i.css') }}?v=1">
@php
    $nombre = static fn($n) => number_format((float)$n, 2, ',', ' ');
    $nbArticles = $inventaire->count();
    $nbMateriels = $installations->sum('installe');
    $totalDepot = $inventaire->sum('disponible');
@endphp
<main class="st21">
    <header class="st21-header">
        <div><p class="st21-eyebrow">GESTION DES ÉQUIPEMENTS</p><h1>Stock et matériel chez les clients</h1>
            <p>Un seul journal pour suivre les achats, les installations et les retours liés aux résiliations.</p></div>
        <a href="{{ route('catalogue021.index') }}">Catalogue commercial</a>
    </header>
    @if(session('succes'))<p class="st21-ok" role="status">{{ session('succes') }}</p>@endif
    @if($errors->any())<div class="st21-error" role="alert"><strong>Vérifier la saisie</strong><ul>@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
    <div class="st21-kpis">
        <article><span>Articles suivis</span><strong>{{ $nbArticles }}</strong></article>
        <article><span>Unités au dépôt</span><strong>{{ $nombre($totalDepot) }}</strong></article>
        <article><span>Unités chez les clients</span><strong>{{ $nombre($nbMateriels) }}</strong></article>
        <article><span>Articles sous seuil</span><strong>{{ $alertes }}</strong></article>
    </div>
    <p class="st21-note">Les indicateurs affichent le stock actuel. Le filtre « Au » s'applique seulement au tableau d'inventaire historique ; le parc client reste calculé à aujourd'hui. Le suivi est réalisé par société, et par site client lorsqu'il est renseigné.</p>
    <form class="st21-filter" method="get" action="{{ route('stock021i.index') }}">
        <label>Matériel chez un client
            <select name="client"><option value="">Tous les clients</option>
                @foreach($clients as $c)<option value="{{ $c->id }}" @selected($client===$c->id)>{{ $c->code }} — {{ $c->nom }}</option>@endforeach
            </select>
        </label>
        <label>Inventaire au <input type="date" name="au" max="{{ now()->toDateString() }}" value="{{ $filtres['au'] ?? '' }}"></label>
        <button type="submit">Appliquer</button>
        <a href="{{ route('stock021i.index') }}">Effacer</a>
    </form>

    @if($peutEcrire)
    <details class="st21-section" @if($errors->any()) open @endif>
        <summary>Enregistrer un mouvement <small>Installation, retour de résiliation, achat, SAV ou inventaire</small></summary>
        <div class="st21-body">
            <p><strong>Installation :</strong> sélectionner l'article, le client et éventuellement le site. La quantité sort du dépôt et est affectée au client. <strong>Retour :</strong> sélectionner le même client, le même site et la série le cas échéant. La quantité revient au dépôt et quitte le parc client.</p>
            <form method="post" action="{{ route('stock021i.mouvement') }}" class="st21-form">@csrf
                <input type="hidden" name="operation_uuid_021i" value="{{ old('operation_uuid_021i', (string)\Illuminate\Support\Str::uuid()) }}">
                <label>Article<select name="article_id" required><option value="">Choisir un article</option>
                    @foreach($inventaire as $a)@if($a->actif)<option value="{{ $a->id }}" @selected(old('article_id')==$a->id)>{{ $a->reference }} — {{ $a->designation }}{{ $a->suivi_serie_021i ? ' (série obligatoire)' : '' }}</option>@endif @endforeach
                </select></label>
                <label>Type de mouvement<select name="type" required><option value="">Choisir</option>
                    @foreach(\App\Services\StockMateriel021I::LIBELLES as $code=>$libelle)<option value="{{ $code }}" @selected(old('type')===$code)>{{ $libelle }}</option>@endforeach
                </select></label>
                <label>Date<input type="date" name="date_mouvement" required max="{{ now()->toDateString() }}" value="{{ old('date_mouvement',now()->toDateString()) }}"></label>
                <label>Quantité<input type="number" name="quantite" min="0.01" step="0.01" required value="{{ old('quantite','1') }}"></label>
                <label>Client (obligatoire pour installation / retour)
                    <select name="client_id"><option value="">Sans client (mouvement de dépôt)</option>
                        @foreach($clients as $c)<option value="{{ $c->id }}" @selected(old('client_id')==$c->id)>{{ $c->code }} — {{ $c->nom }}</option>@endforeach
                    </select></label>
                <label>Site du client (facultatif, doit appartenir au client)
                    <select name="site_client_id_021i"><option value="">Sans site précis</option>
                        @foreach($sites as $s)<option value="{{ $s->id }}" @selected(old('site_client_id_021i')==$s->id)>{{ $s->code }} — {{ $s->nom }} (client n° {{ $s->client_id }})</option>@endforeach
                    </select></label>
                <label>Numéro de série<input name="numero_serie" maxlength="80" value="{{ old('numero_serie') }}" placeholder="Obligatoire pour un article sérialisé"></label>
                <label>Dossier de résiliation (pour un retour)
                    <select name="resiliation_id_021i"><option value="">Non renseigné</option>
                        @foreach($resiliations as $r)<option value="{{ $r->id }}" @selected(old('resiliation_id_021i')==$r->id)>N° {{ $r->id }} — {{ $r->nature }} du {{ $r->date_resiliation }} (client n° {{ $r->client_id }})</option>@endforeach
                    </select></label>
                <label>Document justificatif<input name="reference_document" maxlength="80" required value="{{ old('reference_document') }}" placeholder="Bon d'installation, retour, achat, inventaire..."></label>
                <label>Observations<input name="observations" maxlength="2000" value="{{ old('observations') }}"></label>
                <div class="st21-full"><button type="submit">Enregistrer le mouvement</button><small>Le journal est conservé sans suppression. Corriger les erreurs par un mouvement documenté.</small></div>
            </form>
        </div>
    </details>
    <details class="st21-section" @if($errors->has('reference') || $errors->has('designation')) open @endif>
        <summary>Créer un article <small>Références physiques, seuils et numéro de série</small></summary>
        <div class="st21-body">
            <form method="post" action="{{ route('stock021i.article') }}" class="st21-form">@csrf
                <label>Référence<input name="reference" maxlength="40" value="{{ old('reference') }}" required></label>
                <label>Désignation<input name="designation" maxlength="200" value="{{ old('designation') }}" required></label>
                <label>Catégorie<input name="categorie" maxlength="100" value="{{ old('categorie') }}"></label>
                <label>Unité<input name="unite" maxlength="20" value="{{ old('unite','pièce') }}"></label>
                <label>Seuil d'alerte<input type="number" name="seuil_alerte" min="0" value="{{ old('seuil_alerte','0') }}"></label>
                <label>Prix d'achat indicatif HT (Ar)<input type="number" name="prix_achat" min="0" step="0.01" value="{{ old('prix_achat') }}"></label>
                <label>Suivi individuel<select name="suivi_serie_021i"><option value="0">Quantités par article</option><option value="1" @selected(old('suivi_serie_021i')==='1')>Numéro de série obligatoire</option></select></label>
                <div class="st21-full"><button type="submit">Créer l'article</button></div>
            </form>
        </div>
    </details>
    @endif

    <details class="st21-section" open>
        <summary>Matériel installé chez les clients <small>{{ $installations->count() }} ligne(s) · parc net des retours</small></summary>
        <div class="st21-body st21-table">
            <table><thead><tr><th>Client</th><th>Site</th><th>Article</th><th>Quantité installée</th></tr></thead><tbody>
                @forelse($installations as $r)<tr>
                    <td><a href="{{ route('stock021i.client',$r->client_id) }}">{{ $r->client_code }} — {{ $r->client_nom }}</a></td>
                    <td>{{ $r->site_nom ?? 'Site non précisé' }}</td><td>{{ $r->reference }} · {{ $r->designation }}</td><td>{{ $nombre($r->installe) }}</td>
                </tr>@empty<tr><td colspan="4">Aucun matériel actuellement affecté aux clients sélectionnés.</td></tr>@endforelse
            </tbody></table>
        </div>
    </details>
    <details class="st21-section">
        <summary>Inventaire du dépôt <small>{{ $nbArticles }} référence(s) · seuils et quantités</small></summary>
        <div class="st21-body st21-table"><table><thead><tr><th>Référence</th><th>Article</th><th>Entrées</th><th>Sorties</th><th>Disponible</th><th>Alerte</th>@if($peutEcrire)<th>Gestion</th>@endif</tr></thead><tbody>
            @forelse($inventaire as $a)
            <tr><td>{{ $a->reference }}</td><td>{{ $a->designation }} @if(!$a->actif)<small>(inactif)</small>@endif</td>
                <td>{{ $nombre($a->entrees) }}</td><td>{{ $nombre($a->sorties) }}</td><td>{{ $nombre($a->disponible) }}</td>
                <td>@if((float)$a->disponible<0)À régulariser @elseif((float)$a->disponible===0)Rupture @elseif($a->seuil_alerte!==null && (float)$a->disponible<=(float)$a->seuil_alerte)Sous le seuil @else OK @endif</td>
                @if($peutEcrire)<td><details class="st21-inline"><summary>Modifier</summary>
                <form method="post" action="{{ route('stock021i.article.update',$a->id) }}" class="st21-mini">@csrf @method('PUT')
                    <label>Désignation<input name="designation" value="{{ $a->designation }}" maxlength="200" required></label>
                    <label>Catégorie<input name="categorie" value="{{ $a->categorie }}" maxlength="100"></label>
                    <label>Unité<input name="unite" value="{{ $a->unite }}" maxlength="20"></label>
                    <label>Seuil<input type="number" name="seuil_alerte" value="{{ $a->seuil_alerte }}" min="0"></label>
                    <label>Prix achat HT<input type="number" name="prix_achat" value="{{ $a->prix_achat }}" step="0.01" min="0"></label>
                    <label>Séries<select name="suivi_serie_021i"><option value="0" @selected(!$a->suivi_serie_021i)>Sans suivi obligatoire</option><option value="1" @selected($a->suivi_serie_021i)>Série obligatoire</option></select></label>
                    <label>Statut<select name="actif"><option value="1" @selected($a->actif)>Actif</option><option value="0" @selected(!$a->actif)>Inactif</option></select></label>
                    <button type="submit">Enregistrer</button>
                </form></details></td>@endif</tr>
            @empty<tr><td colspan="{{ $peutEcrire ? 7 : 6 }}">Aucun article créé pour cette société.</td></tr>@endforelse
        </tbody></table></div>
    </details>
    <details class="st21-section">
        <summary>Numéros de série chez les clients <small>{{ $series->count() }} série(s) affectée(s)</small></summary>
        <div class="st21-body st21-table"><table><thead><tr><th>Client</th><th>Site</th><th>Matériel</th><th>Série</th></tr></thead><tbody>
            @forelse($series as $s)<tr><td><a href="{{ route('stock021i.client',$s->client_id) }}">Client n° {{ $s->client_id }}</a></td><td>{{ $s->site_client_id_021i ?? '—' }}</td><td>{{ $s->designation }}</td><td>{{ $s->numero_serie }}</td></tr>
            @empty<tr><td colspan="4">Aucune série installée ou référencée.</td></tr>@endforelse
        </tbody></table></div>
    </details>
    <details class="st21-section">
        <summary>Historique des mouvements <small>Achats, installations, retours, corrections · non effaçable</small></summary>
        <div class="st21-body st21-table"><table><thead><tr><th>Date</th><th>Type</th><th>Article</th><th>Quantité</th><th>Client</th><th>Série</th><th>Document</th></tr></thead><tbody>
            @forelse($mouvements as $m)<tr><td>{{ $m->date_mouvement }}</td><td>{{ \App\Services\StockMateriel021I::LIBELLES[$m->type] ?? $m->type }}</td><td>{{ $m->article_reference }} · {{ $m->article_designation }}</td><td>{{ $nombre($m->quantite) }}</td><td>{{ $m->client_nom ?? '—' }}</td><td>{{ $m->numero_serie ?? '—' }}</td><td>{{ $m->reference_document ?? '—' }}</td></tr>
            @empty<tr><td colspan="7">Aucun mouvement.</td></tr>@endforelse
        </tbody></table>{{ $mouvements->links() }}</div>
    </details>
</main>
@endsection
```

### FILE: resources/views/stock021i/client.blade.php | MODE: create
```php
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021i.css') }}?v=1">
@php
    $nombre = static fn($n) => number_format((float)$n,2,',',' ');
@endphp
<main class="st21">
    <header class="st21-header"><div><p class="st21-eyebrow">PARC INSTALLÉ PAR CLIENT</p>
        <h1>{{ $fiche->code }} — {{ $fiche->nom }}</h1>
        <p>Matériel actuellement affecté au client, net des retours liés aux résiliations et retraits.</p></div>
        <a href="{{ route('stock021i.index') }}">Retour au stock</a></header>
    <details class="st21-section" open><summary>Matériel actuellement installé <small>{{ $installations->count() }} référence(s)/site(s)</small></summary>
        <div class="st21-body st21-table"><table><thead><tr><th>Article</th><th>Site</th><th>Quantité</th></tr></thead><tbody>
            @forelse($installations as $r)<tr><td>{{ $r->reference }} — {{ $r->designation }}</td><td>{{ $r->site_nom ?? 'Site non précisé' }}</td><td>{{ $nombre($r->installe) }}</td></tr>
            @empty<tr><td colspan="3">Aucun matériel actuellement installé chez ce client.</td></tr>@endforelse
        </tbody></table></div>
    </details>
    <details class="st21-section"><summary>Séries identifiées <small>{{ $series->count() }} équipement(s)</small></summary>
        <div class="st21-body st21-table"><table><thead><tr><th>Article</th><th>Site n°</th><th>Numéro de série</th></tr></thead><tbody>
            @forelse($series as $s)<tr><td>{{ $s->designation }}</td><td>{{ $s->site_client_id_021i ?? '—' }}</td><td>{{ $s->numero_serie }}</td></tr>
            @empty<tr><td colspan="3">Aucun numéro de série actif.</td></tr>@endforelse
        </tbody></table></div></details>
    <details class="st21-section"><summary>Historique d'installation et de retrait</summary><div class="st21-body st21-table">
        <table><thead><tr><th>Date</th><th>Opération</th><th>Article</th><th>Quantité</th><th>Série</th><th>Bon</th><th>Dossier de résiliation</th></tr></thead><tbody>
        @forelse($historique as $m)<tr><td>{{ $m->date_mouvement }}</td><td>{{ \App\Services\StockMateriel021I::LIBELLES[$m->type] ?? $m->type }}</td><td>{{ $m->article_reference }} · {{ $m->article_designation }}</td><td>{{ $nombre($m->quantite) }}</td><td>{{ $m->numero_serie ?? '—' }}</td><td>{{ $m->reference_document ?? '—' }}</td><td>{{ $m->resiliation_id_021i ?? '—' }}</td></tr>
        @empty<tr><td colspan="7">Aucun historique.</td></tr>@endforelse
        </tbody></table>{{ $historique->links() }}</div></details>
</main>
@endsection
```

### FILE: public/css/fortitude021i.css | MODE: create
```css
/* 021-I — panneaux professionnels neutres, sans ruban décoratif */
.st21{max-width:1400px;margin:auto;padding:1.1rem 0 2.8rem;color:#293444}
.st21-header{display:flex;align-items:flex-start;justify-content:space-between;gap:1rem;margin-bottom:1rem}
.st21-header h1{font-size:clamp(1.35rem,2.2vw,1.9rem);margin:.2rem 0 .35rem;font-weight:700}
.st21-header p{margin:0;color:#626d7a;max-width:70ch}
.st21-header a,.st21-filter a{color:#324d71;text-decoration:underline;font-size:.88rem}
.st21-eyebrow{font-size:.7rem!important;font-weight:700;letter-spacing:.1em;color:#6f7883!important}
.st21-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.75rem;margin-bottom:.9rem}
.st21-kpis article,.st21-section,.st21-filter,.st21-note{background:#fffefa;border:1px solid #e2ddd5;border-radius:9px}
.st21-kpis article{padding:1rem 1.1rem;display:flex;flex-direction:column;gap:.45rem}
.st21-kpis span{font-size:.8rem;color:#69737e}.st21-kpis strong{font-size:1.4rem;font-weight:700;font-variant-numeric:tabular-nums}
.st21-note{padding:.75rem 1rem;font-size:.85rem;color:#5d6873;margin:0 0 .85rem}
.st21-section{margin-bottom:.72rem;overflow:hidden}.st21-section summary{display:flex;align-items:center;justify-content:space-between;gap:.5rem;cursor:pointer;list-style:none;padding:1rem 1.1rem;font-weight:650}
.st21-section summary::-webkit-details-marker{display:none}.st21-section summary::after{content:'⌄';font-size:1.3rem;color:#6c7986}
.st21-section[open] summary::after{content:'⌃'}.st21-section summary small{font-size:.76rem;font-weight:400;color:#737d89}
.st21-body{border-top:1px solid #eeebe6;padding:1rem 1.1rem}.st21-body p{margin:.15rem 0 .95rem;font-size:.86rem;color:#566372}
.st21-table{overflow-x:auto}.st21 table{border-collapse:collapse;width:100%;font-size:.83rem;min-width:660px}
.st21 th{text-align:left;font-size:.76rem;color:#667180;font-weight:650;background:#f8f6f3}
.st21 th,.st21 td{padding:.68rem .65rem;border-bottom:1px solid #ece8e1;vertical-align:top}
.st21 td a{color:#325b80;text-decoration:underline}
.st21-filter,.st21-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.8rem;align-items:end}
.st21-filter{padding:.85rem 1rem;margin-bottom:1rem;grid-template-columns:2fr 1fr auto auto}
.st21 label{font-size:.82rem;font-weight:600;display:flex;flex-direction:column;gap:.3rem;color:#4a5662}
.st21 input,.st21 select{font:inherit;border:1px solid #c9ced1;border-radius:6px;padding:.58rem;background:white;min-width:0;width:100%;color:#202c36}
.st21 button{border:0;border-radius:6px;background:#283a55;color:white;padding:.65rem 1.05rem;cursor:pointer;font:inherit;font-size:.85rem;font-weight:650}
.st21 button:hover{background:#354f72}.st21-full{grid-column:1/-1;display:flex;align-items:center;gap:1rem;flex-wrap:wrap}
.st21-full small{color:#68717a}.st21-ok,.st21-error{border-radius:6px;padding:.8rem 1rem;margin:.6rem 0}
.st21-ok{background:#e8f4ec;color:#235a39}.st21-error{background:#fff0ef;color:#9a2e31}.st21-error ul{margin:.3rem 0}
@media(max-width:850px){.st21-kpis{grid-template-columns:repeat(2,1fr)}.st21-filter{grid-template-columns:repeat(2,1fr)}}
@media(max-width:520px){.st21-kpis,.st21-filter,.st21-form{grid-template-columns:1fr}.st21-header{flex-direction:column}.st21-section summary{align-items:flex-start;flex-direction:column}.st21-section summary::after{display:none}}

.st21-inline{min-width:160px}.st21-inline summary{padding:.2rem!important;display:block!important;color:#315572;font-size:.8rem}.st21-inline summary::after{display:none}.st21-mini{display:grid;grid-template-columns:1fr;gap:.6rem;padding-top:.5rem;min-width:220px}.st21-mini button{width:100%}
```

### FILE: routes/web.php | MODE: replace
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\Auth\ConnexionController;
use App\Http\Controllers\Auth\MfaController;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Controllers\AvoirController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\EncaissementController;
use App\Http\Controllers\FactureController;
use App\Http\Controllers\FournisseurController;
use App\Http\Controllers\ImportEcrituresController;
use App\Http\Controllers\RecouvrementController;
use App\Http\Controllers\RapprochementController;
use App\Http\Controllers\ReclamationController;
use App\Http\Controllers\SocieteController;
use App\Http\Controllers\TableauDeBordController;
use Illuminate\Support\Facades\Route;

Route::get('/connexion', [ConnexionController::class, 'form'])->name('connexion')->middleware('guest');
Route::post('/connexion', [ConnexionController::class, 'connexion'])->middleware('guest');
Route::post('/deconnexion', [ConnexionController::class, 'deconnexion'])->name('deconnexion')->middleware('auth');

// Le défi MFA reste accessible à une session authentifiée non encore vérifiée.
Route::middleware(['auth', 'throttle:30,1'])->group(function (): void {
    Route::get('/securite/mfa/configurer', [MfaController::class, 'configurer'])->name('mfa.configurer');
    Route::post('/securite/mfa/configurer', [MfaController::class, 'enregistrer'])
        ->middleware('throttle:5,1')->name('mfa.activer');
    Route::get('/securite/mfa/verifier', [MfaController::class, 'verifier'])->name('mfa.verifier');
    Route::post('/securite/mfa/verifier', [MfaController::class, 'valider'])
        ->middleware('throttle:5,1')->name('mfa.valider');
    Route::post('/securite/mfa/secours', [MfaController::class, 'secours'])
        ->middleware('throttle:5,1')->name('mfa.secours');
});

// Toutes les routes métier exigent le second facteur et respectent lecture groupe.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class])->group(function (): void {
    Route::get('/', TableauDeBordController::class)->name('tableau-de-bord');
    Route::post('/societe', [SocieteController::class, 'changer'])->name('societe.changer');

    // ROUTES-STOCK-021I : stock V2, équipements installés, retours et traçabilité.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/stock', [\App\Http\Controllers\StockMateriel021IController::class,'index'])->name('stock021i.index');
        Route::get('/stock/clients/{client}', [\App\Http\Controllers\StockMateriel021IController::class,'client'])->whereNumber('client')->name('stock021i.client');
        Route::post('/stock/articles', [\App\Http\Controllers\StockMateriel021IController::class,'article'])->middleware('throttle:10,1')->name('stock021i.article');
        Route::put('/stock/articles/{article}', [\App\Http\Controllers\StockMateriel021IController::class,'modifierArticle'])->whereNumber('article')->middleware('throttle:10,1')->name('stock021i.article.update');
        Route::post('/stock/mouvements', [\App\Http\Controllers\StockMateriel021IController::class,'mouvement'])->middleware('throttle:15,1')->name('stock021i.mouvement');
    });

    // ROUTES-COMPTE-RESULTAT-021H : données d'exercice, indépendantes des flux bancaires.
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/resultats', [\App\Http\Controllers\CompteResultat021HController::class,'index'])
            ->name('resultats021h.index');
        Route::get('/resultats/groupe', [\App\Http\Controllers\CompteResultat021HController::class,'groupe'])
            ->name('resultats021h.groupe');
        Route::post('/resultats/ecritures', [\App\Http\Controllers\CompteResultat021HController::class,'store'])
            ->middleware('throttle:10,1')->name('resultats021h.store');
        Route::patch('/resultats/ecritures/{ecriture}/annuler', [\App\Http\Controllers\CompteResultat021HController::class,'annuler'])
            ->whereNumber('ecriture')->middleware('throttle:10,1')->name('resultats021h.annuler');
    });

    // ROUTES-PILOTAGE-021C : lecture seule, droits recouvrement contrôlés côté serveur.
    Route::get('/pilotage-financier', \App\Http\Controllers\PilotageFinancier021CController::class)
        ->middleware('throttle:30,1')->name('pilotage021c.index');

    // ROUTES-AGENCES-019 : agence interne de la société active, jamais site client.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/agences', [\App\Http\Controllers\Agence019Controller::class, 'index'])->name('agences019.index');
        Route::post('/agences', [\App\Http\Controllers\Agence019Controller::class, 'store'])
            ->middleware('throttle:10,1')->name('agences019.store');
        Route::put('/agences/{agence}', [\App\Http\Controllers\Agence019Controller::class, 'update'])
            ->whereNumber('agence')->middleware('throttle:10,1')->name('agences019.update');
    });

    // ROUTES-CATALOGUE-021 : accès société active, MFA et lecture groupe hérités.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/catalogue', [\App\Http\Controllers\Catalogue021Controller::class, 'index'])->name('catalogue021.index');
        Route::post('/catalogue', [\App\Http\Controllers\Catalogue021Controller::class, 'store'])
            ->middleware('throttle:10,1')->name('catalogue021.store');
        Route::get('/catalogue/{reference}/modifier', [\App\Http\Controllers\Catalogue021Controller::class, 'edit'])
            ->whereNumber('reference')->name('catalogue021.edit');
        Route::put('/catalogue/{reference}', [\App\Http\Controllers\Catalogue021Controller::class, 'update'])
            ->whereNumber('reference')->middleware('throttle:10,1')->name('catalogue021.update');
        Route::patch('/catalogue/{reference}/statut', [\App\Http\Controllers\Catalogue021Controller::class, 'statut'])
            ->whereNumber('reference')->middleware('throttle:10,1')->name('catalogue021.statut');
    });

    // ROUTES-TRAVAIL-018 : tâches et notifications internes, sans écriture comptable.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/travail', [\App\Http\Controllers\Travail018Controller::class, 'index'])->name('travail018.index');
        Route::post('/travail/taches', [\App\Http\Controllers\Travail018Controller::class, 'store'])
            ->middleware('throttle:10,1')->name('travail018.store');
        Route::get('/travail/taches/{tache}', [\App\Http\Controllers\Travail018Controller::class, 'show'])
            ->whereNumber('tache')->name('travail018.show');
        Route::patch('/travail/taches/{tache}/statut', [\App\Http\Controllers\Travail018Controller::class, 'statut'])
            ->whereNumber('tache')->name('travail018.statut');
        Route::patch('/travail/notifications/{notification}/lire', [\App\Http\Controllers\Travail018Controller::class, 'lire'])
            ->whereNumber('notification')->name('travail018.notifications.lire');
    });
    // ROUTES-GOUVERNANCE-GROUPE-017 : auth + MFA + lecture groupe hérités.
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/groupe/gouvernance', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'index'])
            ->name('groupe017.index');
        Route::post('/groupe/societes', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'creerSociete'])
            ->middleware('throttle:5,1')->name('groupe017.societes.store');
        Route::post('/groupe/habilitations', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'attribuer'])
            ->middleware('throttle:10,1')->name('groupe017.habilitations.store');
        Route::delete('/groupe/habilitations', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'retirer'])
            ->middleware('throttle:10,1')->name('groupe017.habilitations.destroy');
    });
    // ROUTES-CLIENTS
    // ROUTES-TRESORERIE-021G : soldes des comptes, transferts internes, relevés et rapprochements.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/tresorerie/comptes', [\App\Http\Controllers\RapprochementBancaire021GController::class,'index'])
            ->name('tresorerie021g.index');
        Route::get('/tresorerie/comptes/{compte}', [\App\Http\Controllers\RapprochementBancaire021GController::class,'voirCompte'])
            ->whereNumber('compte')->name('tresorerie021g.compte');
        Route::post('/tresorerie/comptes/{compte}/ouverture', [\App\Http\Controllers\RapprochementBancaire021GController::class,'ouverture'])
            ->whereNumber('compte')->middleware('throttle:10,1')->name('tresorerie021g.ouverture');
        Route::post('/tresorerie/comptes/{compte}/releves', [\App\Http\Controllers\RapprochementBancaire021GController::class,'relever'])
            ->whereNumber('compte')->middleware('throttle:10,1')->name('tresorerie021g.releve');
        Route::post('/tresorerie/comptes/{compte}/lignes/{ligne}/rapprocher', [\App\Http\Controllers\RapprochementBancaire021GController::class,'rapprocher'])
            ->whereNumber('compte')->whereNumber('ligne')->middleware('throttle:10,1')->name('tresorerie021g.rapprocher');
        Route::patch('/tresorerie/comptes/{compte}/lignes/{ligne}/dissocier', [\App\Http\Controllers\RapprochementBancaire021GController::class,'dissocier'])
            ->whereNumber('compte')->whereNumber('ligne')->middleware('throttle:10,1')->name('tresorerie021g.dissocier');
        Route::patch('/tresorerie/comptes/{compte}/lignes/{ligne}/annuler', [\App\Http\Controllers\RapprochementBancaire021GController::class,'annulerLigne'])
            ->whereNumber('compte')->whereNumber('ligne')->middleware('throttle:10,1')->name('tresorerie021g.ligne.annuler');
        Route::post('/tresorerie/virements', [\App\Http\Controllers\RapprochementBancaire021GController::class,'virement'])
            ->middleware('throttle:10,1')->name('tresorerie021g.virement');
        Route::patch('/tresorerie/virements/{virement}/annuler', [\App\Http\Controllers\RapprochementBancaire021GController::class,'annulerVirement'])
            ->whereNumber('virement')->middleware('throttle:10,1')->name('tresorerie021g.virement.annuler');
    });
    // ROUTES-TRESORERIE-021F : journal des sorties effectivement payées, indépendant des prévisions.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/tresorerie/decaissements', [\App\Http\Controllers\Decaissements021FController::class,'index'])
            ->name('tresorerie021f.index');
        Route::post('/tresorerie/decaissements', [\App\Http\Controllers\Decaissements021FController::class,'store'])
            ->middleware('throttle:10,1')->name('tresorerie021f.store');
        Route::patch('/tresorerie/decaissements/{decaissement}/annuler',
            [\App\Http\Controllers\Decaissements021FController::class,'annuler'])
            ->whereNumber('decaissement')->middleware('throttle:10,1')->name('tresorerie021f.annuler');
    });
    // ROUTES-TRESORERIE-016
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/tresorerie', [\App\Http\Controllers\TresorerieController::class, 'index'])->name('tresorerie.index');
        Route::post('/tresorerie/previsions', [\App\Http\Controllers\TresorerieController::class, 'store'])
            ->middleware('throttle:10,1')->name('tresorerie.store');
        Route::patch('/tresorerie/previsions/{prevision}/annuler', [\App\Http\Controllers\TresorerieController::class, 'annuler'])
            ->whereNumber('prevision')->middleware('throttle:10,1')->name('tresorerie.annuler');
    });
    // ROUTES-OPERATIONS-015
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/operations', [\App\Http\Controllers\OperationsController::class, 'index'])->name('operations.index');
        Route::post('/operations/tickets', [\App\Http\Controllers\OperationsController::class, 'storeTicket'])->name('operations.tickets.store');
        Route::get('/operations/tickets/{ticket}', [\App\Http\Controllers\OperationsController::class, 'showTicket'])->whereNumber('ticket')->name('operations.tickets.show');
        Route::patch('/operations/tickets/{ticket}/statut', [\App\Http\Controllers\OperationsController::class, 'statutTicket'])->whereNumber('ticket')->name('operations.tickets.statut');
        Route::post('/operations/tickets/{ticket}/interventions', [\App\Http\Controllers\OperationsController::class, 'storeIntervention'])->whereNumber('ticket')->name('operations.interventions.store');
        Route::patch('/operations/tickets/{ticket}/interventions/{intervention}/terminer', [\App\Http\Controllers\OperationsController::class, 'terminerIntervention'])->whereNumber('ticket')->whereNumber('intervention')->name('operations.interventions.terminer');
        Route::post('/operations/maintenance', [\App\Http\Controllers\OperationsController::class, 'storePlan'])->name('operations.maintenance.store');
    });
    // ROUTES-CONTRATS-014
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/contrats', [\App\Http\Controllers\ContratClientController::class, 'index'])->name('contrats.index');
        Route::get('/contrats/nouveau', [\App\Http\Controllers\ContratClientController::class, 'create'])->name('contrats.create');
        Route::post('/contrats', [\App\Http\Controllers\ContratClientController::class, 'store'])->name('contrats.store');
        Route::get('/contrats/{contrat}', [\App\Http\Controllers\ContratClientController::class, 'show'])->whereNumber('contrat')->name('contrats.show');
        Route::patch('/contrats/{contrat}/statut', [\App\Http\Controllers\ContratClientController::class, 'statut'])->whereNumber('contrat')->name('contrats.statut');
        Route::post('/contrats/{contrat}/planifier', [\App\Http\Controllers\ContratClientController::class, 'planifier'])->whereNumber('contrat')->name('contrats.planifier');
        Route::patch('/contrats/{contrat}/echeances/{echeance}/preparer', [\App\Http\Controllers\ContratClientController::class, 'preparer'])->whereNumber('contrat')->whereNumber('echeance')->name('contrats.echeances.preparer');
    });
    // ROUTES-COMMERCIAL-013
    Route::middleware('throttle:50,1')->group(function (): void {
        Route::get('/commercial', [\App\Http\Controllers\CommercialController::class, 'index'])->name('commercial.index');
        Route::post('/commercial/prospects', [\App\Http\Controllers\CommercialController::class, 'storeProspect'])->name('commercial.prospects.store');
        Route::get('/commercial/prospects/{prospect}', [\App\Http\Controllers\CommercialController::class, 'showProspect'])->name('commercial.prospects.show');
        Route::put('/commercial/prospects/{prospect}', [\App\Http\Controllers\CommercialController::class, 'updateProspect'])->name('commercial.prospects.update');
        Route::post('/commercial/prospects/{prospect}/opportunites', [\App\Http\Controllers\CommercialController::class, 'storeOpportunite'])->name('commercial.opportunites.store');
        Route::get('/commercial/opportunites/{opportunite}', [\App\Http\Controllers\CommercialController::class, 'showOpportunite'])->name('commercial.opportunites.show');
        Route::put('/commercial/opportunites/{opportunite}', [\App\Http\Controllers\CommercialController::class, 'updateOpportunite'])->name('commercial.opportunites.update');
        Route::post('/commercial/opportunites/{opportunite}/activites', [\App\Http\Controllers\CommercialController::class, 'storeActivite'])->name('commercial.activites.store');
    });
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/clients', [ClientController::class, 'index'])->name('clients.index');
        Route::get('/clients/nouveau', [ClientController::class, 'create'])->name('clients.create');
        Route::post('/clients', [ClientController::class, 'store'])->name('clients.store');
        Route::get('/clients/importer', [ClientController::class, 'importer'])->name('clients.import');
        Route::post('/clients/importer', [ClientController::class, 'importerFichier'])
            ->middleware('throttle:5,1')->name('clients.import.store');
        Route::get('/clients/{client}', [ClientController::class, 'show'])->name('clients.show');
        Route::get('/clients/{client}/modifier', [ClientController::class, 'edit'])->name('clients.edit');
        Route::put('/clients/{client}', [ClientController::class, 'update'])->name('clients.update');
        // ROUTES-CLIENT-360 (LIVRAISON-012)
        Route::get('/clients/{client}/360', [\App\Http\Controllers\Client360Controller::class, 'show'])
            ->name('clients.360');
        Route::post('/clients/{client}/contacts', [\App\Http\Controllers\Client360Controller::class, 'storeContact'])
            ->middleware('throttle:20,1')->name('clients.contacts.store');
        Route::put('/clients/{client}/contacts/{contact}', [\App\Http\Controllers\Client360Controller::class, 'updateContact'])
            ->whereNumber('contact')->middleware('throttle:20,1')->name('clients.contacts.update');
        Route::post('/clients/{client}/sites', [\App\Http\Controllers\Client360Controller::class, 'storeSite'])
            ->middleware('throttle:20,1')->name('clients.sites.store');
        Route::put('/clients/{client}/sites/{site}', [\App\Http\Controllers\Client360Controller::class, 'updateSite'])
            ->whereNumber('site')->middleware('throttle:20,1')->name('clients.sites.update');
    });

    // ROUTES-FACTURES
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/factures', [FactureController::class, 'index'])->name('factures.index');
        Route::get('/factures/nouvelle', [FactureController::class, 'create'])->name('factures.create');
        Route::post('/factures', [FactureController::class, 'store'])->name('factures.store');
        Route::get('/factures/{facture}', [FactureController::class, 'show'])->name('factures.show');
        Route::get('/encaissements', [EncaissementController::class, 'index'])->name('encaissements.index');
        Route::get('/encaissements/nouveau', [EncaissementController::class, 'create'])->name('encaissements.create');
        Route::post('/encaissements', [EncaissementController::class, 'store'])->name('encaissements.store');
        Route::get('/factures-a-creer', [EncaissementController::class, 'aCreer'])->name('encaissements.a-creer');
        Route::get('/avoirs', [AvoirController::class, 'index'])->name('avoirs.index');
        Route::get('/avoirs/nouveau', [AvoirController::class, 'create'])->name('avoirs.create');
        Route::post('/avoirs', [AvoirController::class, 'store'])->name('avoirs.store');
    });
    // ROUTES-CENTRE-IMPORTS-020 : même groupe auth + MFA + lecture groupe.
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/imports', [\App\Http\Controllers\CentreImport020Controller::class, 'index'])
            ->name('imports020.index');
        Route::post('/imports/charger', [\App\Http\Controllers\CentreImport020Controller::class, 'charger'])
            ->middleware('throttle:5,1')->name('imports020.charger');
        Route::get('/imports/correspondance', [\App\Http\Controllers\CentreImport020Controller::class, 'correspondance'])
            ->name('imports020.correspondance');
        Route::post('/imports/preparer', [\App\Http\Controllers\CentreImport020Controller::class, 'preparer'])
            ->middleware('throttle:5,1')->name('imports020.preparer');
        Route::get('/imports/apercu', [\App\Http\Controllers\CentreImport020Controller::class, 'apercu'])
            ->name('imports020.apercu');
        Route::post('/imports/confirmer', [\App\Http\Controllers\CentreImport020Controller::class, 'confirmer'])
            ->middleware('throttle:3,1')->name('imports020.confirmer');
    });
    // ROUTES-IMPORTS-FINANCIERS
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/imports-financiers', [ImportEcrituresController::class, 'index'])->name('imports-financiers.index');
        Route::post('/imports-financiers/apercu', [ImportEcrituresController::class, 'charger'])
            ->middleware('throttle:5,1')->name('imports-financiers.charger');
        Route::get('/imports-financiers/apercu', [ImportEcrituresController::class, 'apercu'])
            ->name('imports-financiers.apercu');
        Route::post('/imports-financiers/confirmer', [ImportEcrituresController::class, 'confirmer'])
            ->middleware('throttle:3,1')->name('imports-financiers.confirmer');
    });

    // ROUTES-RAPPROCHEMENT
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/rapprochement', [RapprochementController::class, 'index'])->name('rapprochement.index');
        Route::post('/rapprochement/comparer', [RapprochementController::class, 'comparer'])->name('rapprochement.comparer');
    });

    // ROUTES-FOURNISSEURS (LIVRAISON-007)
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/fournisseurs', [FournisseurController::class, 'index'])->name('fournisseurs.index');
        Route::get('/fournisseurs/nouvelle', [FournisseurController::class, 'create'])->name('fournisseurs.create');
        Route::post('/fournisseurs', [FournisseurController::class, 'store'])->name('fournisseurs.store');
        Route::get('/fournisseurs/{factureFournisseur}', [FournisseurController::class, 'show'])->name('fournisseurs.show');
        Route::post('/fournisseurs/{factureFournisseur}/paiements', [FournisseurController::class, 'payer'])
            ->middleware('throttle:10,1')->name('fournisseurs.payer');
    });

    // ROUTES-RECLAMATIONS (LIVRAISON-008)
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/reclamations', [ReclamationController::class, 'index'])->name('reclamations.index');
        Route::get('/reclamations/nouvelle', [ReclamationController::class, 'create'])->name('reclamations.create');
        Route::post('/reclamations', [ReclamationController::class, 'store'])
            ->middleware('throttle:10,1')->name('reclamations.store');
        Route::get('/reclamations/{reclamation}', [ReclamationController::class, 'show'])->name('reclamations.show');
        Route::put('/reclamations/{reclamation}/statut', [ReclamationController::class, 'changerStatut'])
            ->middleware('throttle:20,1')->name('reclamations.statut');
        Route::post('/reclamations/{reclamation}/echanges', [ReclamationController::class, 'ajouterEchange'])
            ->middleware('throttle:20,1')->name('reclamations.echanges.store');
    });


    // ROUTES-HOLDING (LIVRAISON-010)
    Route::get('/holding', \App\Http\Controllers\HoldingController::class)
        ->middleware('throttle:30,1')->name('holding.index');

    // ROUTES-STATISTIQUES (LIVRAISON-009)
    Route::get('/statistiques-periode', \App\Http\Controllers\StatistiquesPeriodeController::class)
        ->middleware('throttle:30,1')->name('statistiques.periode');

    // ROUTES-RECOUVREMENT
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/recouvrement', [RecouvrementController::class, 'index'])->name('recouvrement.index');
        Route::get('/recouvrement/rapport', [RecouvrementController::class, 'rapport'])->name('recouvrement.rapport');
        Route::get('/recouvrement/{client}', [RecouvrementController::class, 'show'])->name('recouvrement.show');
        Route::put('/recouvrement/{client}/dossier', [RecouvrementController::class, 'enregistrerDossier'])->name('recouvrement.dossier');
        Route::post('/recouvrement/{client}/actions', [RecouvrementController::class, 'enregistrerAction'])->name('recouvrement.actions.store');
    });
});
```

### FILE: resources/views/layouts/navigation019.blade.php | MODE: replace
```php
<a class="nav-home-019" href="{{ route('tableau-de-bord') }}" @if(request()->routeIs('tableau-de-bord')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'dashboard'])<span>Tableau de bord</span></a>
@if(\App\Support\AccesHolding::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('holding.*', 'groupe017.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'group'])<span>Holding et gouvernance</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('holding.index') }}" @if(request()->routeIs('holding.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Vue Holding</span></a>
            <a href="{{ route('groupe017.index') }}" @if(request()->routeIs('groupe017.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'shield'])<span>Gouvernance groupe</span></a>
        </div>
    </details>
@endif
@can('viewAny', \App\Models\Client::class)
    <details class="nav-group-019" @if(request()->routeIs('clients.*', 'agences019.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'clients'])<span>Clients et agences</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('clients.index') }}" @if(request()->routeIs('clients.index', 'clients.show', 'clients.360', 'clients.edit', 'clients.create')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'clients'])<span>Clients 360°</span></a>
            <a href="{{ route('agences019.index') }}" @if(request()->routeIs('agences019.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'agency'])<span>Agences</span></a>
            @can('import', \App\Models\Client::class)<a href="{{ route('clients.import') }}">@include('layouts.icon019b', ['name' => 'import'])<span>Importer des clients</span></a>@endcan
        </div>
    </details>
@endcan
@if(\Illuminate\Support\Facades\Gate::allows('import', \App\Models\Client::class)
    || \App\Support\AccesComptable::ecrire(auth()->user())
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Client::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Facture::class))
    <details class="nav-group-019" @if(request()->routeIs('imports020.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'import'])<span>Importation des données</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('imports020.index') }}" @if(request()->routeIs('imports020.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'import'])<span>Centre d'importation</span></a>
        </div>
    </details>
@endif
@can('viewAny', \App\Models\Prospect::class)
    <details class="nav-group-019" @if(request()->routeIs('commercial.*', 'contrats.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Gestion commerciale</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('commercial.index') }}" @if(request()->routeIs('commercial.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Prospects · Devis · Proformas</span></a>
            <a href="{{ route('contrats.index') }}" @if(request()->routeIs('contrats.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'contract'])<span>Contrats · Échéances</span></a>
        </div>
    </details>
@endcan
@if(\App\Support\AccesStock021I::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('stock021i.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wrench'])<span>Stocks et équipements</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('stock021i.index') }}" @if(request()->routeIs('stock021i.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Stock · Matériel chez les clients</span></a>
        </div>
    </details>
@endif
@if(\App\Support\AccesCatalogue021::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('catalogue021.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Catalogue commercial</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('catalogue021.index') }}" @if(request()->routeIs('catalogue021.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Produits · Services · Tarifs</span></a>
        </div>
    </details>
@endif
@if(\Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Facture::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\FactureFournisseur::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\PrevisionTresorerie::class))
    <details class="nav-group-019" @if(request()->routeIs('factures.*','encaissements.*','avoirs.*','rapprochement.*','statistiques.*','imports-financiers.*','tresorerie.*','tresorerie021f.*','tresorerie021g.*','resultats021h.*','fournisseurs.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'finance'])<span>Finance et trésorerie</span></summary>
        <div class="nav-links-019">
            @can('viewAny', \App\Models\Facture::class)
            <a href="{{ route('factures.index') }}" @if(request()->routeIs('factures.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Factures</span></a>
            <a href="{{ route('encaissements.index') }}" @if(request()->routeIs('encaissements.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Encaissements</span></a>
            <a href="{{ route('encaissements.a-creer') }}" @if(request()->routeIs('encaissements.a-creer')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Factures à créer</span></a>
            <a href="{{ route('avoirs.index') }}" @if(request()->routeIs('avoirs.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'receipt'])<span>Avoirs</span></a>
            <a href="{{ route('rapprochement.index') }}" @if(request()->routeIs('rapprochement.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'link'])<span>Rapprochement</span></a>
            <a href="{{ route('statistiques.periode') }}" @if(request()->routeIs('statistiques.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Statistiques par période</span></a>
            @can('create', \App\Models\Facture::class)
                <a href="{{ route('imports-financiers.index') }}" @if(request()->routeIs('imports-financiers.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'import'])<span>Importer les écritures</span></a>
            @endcan
            @endcan
            @can('viewAny', \App\Models\FactureFournisseur::class)
                <a href="{{ route('fournisseurs.index') }}" @if(request()->routeIs('fournisseurs.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'truck'])<span>Factures fournisseurs</span></a>
            @endcan
            @can('viewAny', \App\Models\PrevisionTresorerie::class)
                <a href="{{ route('tresorerie.index') }}" @if(request()->routeIs('tresorerie.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'finance'])<span>Trésorerie</span></a>
                <a href="{{ route('tresorerie021f.index') }}" @if(request()->routeIs('tresorerie021f.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Décaissements réalisés</span></a>
                <a href="{{ route('tresorerie021g.index') }}" @if(request()->routeIs('tresorerie021g.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'finance'])<span>Soldes et rapprochements</span></a>
                <a href="{{ route('resultats021h.index') }}" @if(request()->routeIs('resultats021h.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Résultat de gestion</span></a>
                @if(in_array((string)(auth()->user()->acces_groupe ?? ''),['lecture','complet'],true))
                    <a href="{{ route('resultats021h.groupe') }}" @if(request()->routeIs('resultats021h.groupe')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Comparatif résultats groupe</span></a>
                @endif
            @endcan
        </div>
    </details>
@endif
@can('viewAny', \App\Models\RecouvrementDossier::class)
    <details class="nav-group-019" @if(request()->routeIs('recouvrement.*','pilotage021c.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wallet'])<span>Recouvrement</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('recouvrement.index') }}" @if(request()->routeIs('recouvrement.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Situation clients</span></a>
            <a href="{{ route('pilotage021c.index') }}" @if(request()->routeIs('pilotage021c.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Pilotage financier avancé</span></a>
            <a href="{{ route('recouvrement.index', ['suivi' => 'relance']) }}">@include('layouts.icon019b', ['name' => 'wallet'])<span>Relances à faire</span></a>
            <a href="{{ route('recouvrement.rapport') }}" @if(request()->routeIs('recouvrement.rapport')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Compte rendu journalier</span></a>
        </div>
    </details>
@endcan
@if(\Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Reclamation::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\TicketService::class))
    <details class="nav-group-019" @if(request()->routeIs('operations.*','reclamations.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wrench'])<span>Service et opérations</span></summary>
        <div class="nav-links-019">
            @can('viewAny', \App\Models\TicketService::class)
                <a href="{{ route('operations.index') }}" @if(request()->routeIs('operations.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>SAV · Interventions · Maintenance</span></a>
            @endcan
            @can('viewAny', \App\Models\Reclamation::class)
                <a href="{{ route('reclamations.index') }}" @if(request()->routeIs('reclamations.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'alert'])<span>Réclamations clients</span></a>
            @endcan
        </div>
    </details>
@endif
@can('viewAny', \App\Models\TacheOperationnelle::class)
    <details class="nav-group-019" @if(request()->routeIs('travail018.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'tasks'])<span>Mon travail</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('travail018.index') }}" @if(request()->routeIs('travail018.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'tasks'])<span>Tâches · Notifications</span></a>
        </div>
    </details>
@endcan
```

### FILE: tests/Unit/StockMateriel021ITest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\StockMateriel021I;
use PHPUnit\Framework\TestCase;

final class StockMateriel021ITest extends TestCase
{
    private function source(string $path): string
    {
        return (string)file_get_contents(dirname(__DIR__,2).'/'.$path);
    }

    public function test_types_de_mouvements_v2_conserves(): void
    {
        self::assertCount(8,StockMateriel021I::LIBELLES);
        self::assertContains('sortie_installation',StockMateriel021I::SORTIES);
        self::assertContains('entree_retour_resiliation',StockMateriel021I::ENTREES);
    }

    public function test_migration_additive_et_sans_destruction_historique(): void
    {
        $s=$this->source('database/migrations/2026_11_01_021900_etendre_mouvements_stock_021i.php');
        self::assertStringContainsString("Schema::table('mouvements_stock'",$s);
        self::assertStringContainsString('site_client_id_021i',$s);
        self::assertStringContainsString('resiliation_id_021i',$s);
        self::assertStringNotContainsString('Schema::create(\'mouvements_stock\'',$s);
        self::assertStringContainsString('uq_021i_operation',$s);
    }

    public function test_ecriture_stock_et_client_sous_verrou_transactionnel(): void
    {
        $s=$this->source('app/Services/StockMateriel021I.php');
        self::assertStringContainsString('DB::transaction',$s);
        self::assertStringContainsString('lockForUpdate',$s);
        self::assertStringContainsString('Stock insuffisant',$s);
        self::assertStringContainsString('quantité supérieure',$s);
        self::assertStringContainsString('serie',$s);
        self::assertStringNotContainsString('->delete()',$s);
    }

    public function test_droits_et_societe_active(): void
    {
        $controller=$this->source('app/Http/Controllers/StockMateriel021IController.php');
        $acces=$this->source('app/Support/AccesStock021I.php');
        self::assertStringContainsString('SocieteActive::id',$controller);
        self::assertStringContainsString('AccesStock021I::ecrire',$controller);
        self::assertStringContainsString("$".'user->acces_groupe === \'lecture\'',$acces);
    }

    public function test_routes_mfa_et_throttle(): void
    {
        $s=$this->source('routes/web.php');
        self::assertStringContainsString('ROUTES-STOCK-021I',$s);
        self::assertStringContainsString('VerifierMfaFortitude::class',$s);
        self::assertStringContainsString("->name('stock021i.mouvement')",$s);
        self::assertStringContainsString("->name('stock021i.client')",$s);
        self::assertStringContainsString('throttle:15,1',$s);
    }

    public function test_vue_stock_avec_parc_client_et_deroulants(): void
    {
        $s=$this->source('resources/views/stock021i/index.blade.php');
        self::assertStringContainsString('Matériel installé chez les clients',$s);
        self::assertStringContainsString('Retour après résiliation',$this->source('app/Services/StockMateriel021I.php'));
        self::assertStringContainsString('<details',$s);
        self::assertSame(1,substr_count($s,'@section('));
        self::assertSame(1,substr_count($s,'@endsection'));
    }
}
```

### FILE: tests/Feature/StockMateriel021IFeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Services\StockMateriel021I;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class StockMateriel021IFeatureTest extends TestCase
{
    private int $s;
    private int $client;
    private int $site;
    private int $article;
    private StockMateriel021I $service;
    private int $seq=0;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDatabaseName()!=='fortitude_test') {
            throw new \LogicException('ARRÊT : les tests 021-I utilisent exclusivement fortitude_test.');
        }
        DB::beginTransaction();
        $soc=DB::table('societes')->orderBy('id')->value('id');
        if ($soc===null) {
            // Identifiant explicite sans solliciter AUTO_INCREMENT TINYINT déjà saturé.
            $id=null;
            for($n=220;$n<=254;$n++) {
                if(!DB::table('societes')->where('id',$n)->exists()) { $id=$n; break; }
            }
            if ($id===null) { throw new \LogicException('Pas de société disponible pour la fixture 021-I.'); }
            DB::table('societes')->insert(['id'=>$id,'code'=>'STOCK21I','nom'=>'Société de test stock','actif'=>1]);
            $soc=$id;
        }
        $this->s=(int)$soc;
        $this->client=(int)DB::table('clients')->insertGetId(['societe_id'=>$this->s,'code'=>'ST21-CLIENT','nom'=>'Client test matériel']);
        $this->site=(int)DB::table('sites_clients')->insertGetId([
            'societe_id'=>$this->s,'client_id'=>$this->client,'code'=>'ST21-SITE','nom'=>'Site client pilote',
        ]);
        $this->article=(int)DB::table('articles')->insertGetId([
            'societe_id'=>$this->s,'reference'=>'ST21-CAMERA','designation'=>'Caméra de test',
            'seuil_alerte'=>1,'actif'=>1,'suivi_serie_021i'=>0,
        ]);
        $this->service=new StockMateriel021I();
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel()>0) { DB::rollBack(); }
        parent::tearDown();
    }

    private function mouvement(string $type,string $q,?int $client=null,?int $site=null,?string $serie=null,?int $resiliation=null): int
    {
        ++$this->seq;
        return $this->service->mouvement($this->s,[
            'article_id'=>$this->article,'type'=>$type,'date_mouvement'=>'2026-08-01',
            'quantite'=>$q,'client_id'=>$client,'site_client_id_021i'=>$site,
            'resiliation_id_021i'=>$resiliation,'numero_serie'=>$serie,
            'reference_document'=>'DOCUMENT-'.$this->seq,
            'operation_uuid_021i'=>sprintf('00000000-0000-4000-8000-%012d',$this->seq),
        ],null);
    }

    public function test_achat_installation_et_retour_met_a_jour_depot_et_parc_client(): void
    {
        $this->mouvement('entree_achat','5');
        $this->mouvement('sortie_installation','3',$this->client,$this->site);
        self::assertSame('2.00',(string)$this->service->inventaire($this->s)->firstWhere('id',$this->article)->disponible);
        self::assertEquals(3,(float)$this->service->materielClients($this->s,$this->client)->first()->installe);
        $this->mouvement('entree_retour_resiliation','2',$this->client,$this->site);
        self::assertSame('4.00',(string)$this->service->inventaire($this->s)->firstWhere('id',$this->article)->disponible);
        self::assertEquals(1,(float)$this->service->materielClients($this->s,$this->client)->first()->installe);
    }

    public function test_sortie_superieure_au_stock_interdite(): void
    {
        $this->mouvement('entree_achat','1');
        $this->expectException(ValidationException::class);
        $this->mouvement('sortie_installation','2',$this->client,$this->site);
    }

    public function test_retour_superieur_au_parc_interdit(): void
    {
        $this->mouvement('entree_achat','2');
        $this->mouvement('sortie_installation','1',$this->client,$this->site);
        $this->expectException(ValidationException::class);
        $this->mouvement('entree_retour_resiliation','2',$this->client,$this->site);
    }

    public function test_numero_serie_installe_revient_et_peut_etre_reinstalle(): void
    {
        DB::table('articles')->where('id',$this->article)->update(['suivi_serie_021i'=>1]);
        $this->mouvement('entree_achat','1',null,null,'CAM-021I-0001');
        $this->mouvement('sortie_installation','1',$this->client,$this->site,'CAM-021I-0001');
        self::assertCount(1,$this->service->seriesInstallees($this->s,$this->client));
        $this->mouvement('entree_retour_resiliation','1',$this->client,$this->site,'CAM-021I-0001');
        self::assertCount(0,$this->service->seriesInstallees($this->s,$this->client));
        $this->mouvement('sortie_installation','1',$this->client,$this->site,'CAM-021I-0001');
        self::assertCount(1,$this->service->seriesInstallees($this->s,$this->client));
    }

    public function test_site_appartient_obligatoirement_au_client(): void
    {
        $autre=(int)DB::table('clients')->insertGetId(['societe_id'=>$this->s,'code'=>'ST21-AUTRE','nom'=>'Autre client']);
        $this->mouvement('entree_achat','1');
        $this->expectException(ValidationException::class);
        $this->mouvement('sortie_installation','1',$autre,$this->site);
    }

    public function test_resiliation_d_un_autre_client_ne_peut_pas_justifier_un_retour(): void
    {
        $autre=(int)DB::table('clients')->insertGetId(['societe_id'=>$this->s,'code'=>'ST21-RES-AUTRE','nom'=>'Autre client résilié']);
        $resiliation=(int)DB::table('resiliations')->insertGetId([
            'societe_id'=>$this->s,'client_id'=>$autre,'date_resiliation'=>'2026-07-01','nature'=>'resiliation',
        ]);
        $this->mouvement('entree_achat','2');
        $this->mouvement('sortie_installation','1',$this->client,$this->site);
        $this->expectException(ValidationException::class);
        $this->mouvement('entree_retour_resiliation','1',$this->client,$this->site,null,$resiliation);
    }

    public function test_une_serie_deja_installee_ne_peut_pas_etre_rachetee(): void
    {
        DB::table('articles')->where('id',$this->article)->update(['suivi_serie_021i'=>1]);
        $this->mouvement('entree_achat','1',null,null,'CAM-021I-0002');
        $this->mouvement('sortie_installation','1',$this->client,$this->site,'CAM-021I-0002');
        $this->expectException(ValidationException::class);
        $this->mouvement('entree_achat','1',null,null,'CAM-021I-0002');
    }

    public function test_rapport_blade_se_compile(): void
    {
        foreach(['index','client'] as $vue) {
            $contenu=(string)file_get_contents(resource_path('views/stock021i/'.$vue.'.blade.php'));
            $compile=Blade::compileString($contenu);
            try { eval('if(false){ ?>'.$compile.'<?php }'); }
            catch(\ParseError $e) { self::fail('Blade '.$vue.' : '.$e->getMessage()); }
            self::assertNotSame('',$compile);
        }
    }
}
```

### FILE: phpunit.fortitude021i.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 021-I — Stock et parc client">
        <file>tests/Unit/StockMateriel021ITest.php</file>
        <file>tests/Feature/StockMateriel021IFeatureTest.php</file>
    </testsuite></testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
```

