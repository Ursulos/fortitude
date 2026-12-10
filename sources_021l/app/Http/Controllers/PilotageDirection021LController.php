<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\PilotageDirection021L;
use App\Support\AccesDirection021L as Acces;
use App\Support\IndicateursDirection021L as I;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PilotageDirection021LController extends Controller
{
    private function annee(Request $request): int
    {
        $v=$request->validate(['annee'=>['nullable','integer','between:2020,2100']]);
        return (int)($v['annee']??now()->year);
    }

    public function index(Request $request,PilotageDirection021L $service): View
    {
        abort_unless(Acces::societe($request->user()),403);
        $annee=$this->annee($request);
        $societe=SocieteActive::id($request->user());
        abort_unless(DB::table('societes')->where('id',$societe)->where('actif',1)->exists(),403);
        $nomSociete=(string) DB::table('societes')->where('id',$societe)->value('nom');
        $rapport=$service->lire($societe,$annee);
        $maximum=I::maximum($rapport['mois']);
        return view('direction021l/index',compact('annee','nomSociete','rapport','maximum'));
    }

    public function groupe(Request $request,PilotageDirection021L $service): View
    {
        abort_unless(Acces::groupe($request->user()),403);
        $annee=$this->annee($request);
        $societes=DB::table('societes')->where('actif',1)->orderBy('nom')->get(['id','nom','code']);
        $rapports=[];
        foreach($societes as $s){
            $rapports[]=['id'=>(int)$s->id,'nom'=>(string)$s->nom,'code'=>(string)$s->code,
                'data'=>$service->lire((int)$s->id,$annee)];
        }
        $totaux=I::consolidation(array_column($rapports,'data'));
        return view('direction021l/groupe',compact('annee','rapports','totaux'));
    }
}
