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
        if (isset($d['resiliation_id_021i']) && DB::table('dossiers_resiliation_021j')
            ->where('societe_id',$societe)->where('resiliation_id',(int)$d['resiliation_id_021i'])->exists()) {
            throw ValidationException::withMessages(['resiliation_id_021i' =>
                'Pour ce dossier, utiliser le formulaire de restitution contrôlée depuis Résiliations.']);
        }
        $service->mouvement($societe,$d,(int)$request->user()->id);
        return redirect()->route('stock021i.index')->with('succes','Mouvement enregistré ; les soldes du dépôt et du client sont actualisés.');
    }
}
