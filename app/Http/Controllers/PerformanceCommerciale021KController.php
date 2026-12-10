<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\PerformanceCommerciale021K;
use App\Support\AccesPerformance021K as Acces;
use App\Support\IndicateursCommerciaux021K as I;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class PerformanceCommerciale021KController extends Controller
{
    private function societe(Request $request, bool $modifier=false): int
    {
        abort_unless($modifier ? Acces::administrer($request->user()) : Acces::voir($request->user()),403);
        return SocieteActive::id($request->user());
    }

    public function index(Request $request, PerformanceCommerciale021K $service): View
    {
        $societe=$this->societe($request);
        $filtre=$request->validate([
            'du'=>['nullable','regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'au'=>['nullable','regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'agence'=>['nullable','integer',Rule::exists('agences','id')->where('societe_id',$societe)],
        ]);
        $du=$filtre['du'] ?? now()->startOfYear()->format('Y-m');
        $au=$filtre['au'] ?? now()->format('Y-m');
        try { I::dates($du,$au); }
        catch (\InvalidArgumentException $e) { abort(422,$e->getMessage()); }
        $agence=isset($filtre['agence']) ? (int)$filtre['agence'] : null;
        $bilan=$service->lire($societe,$du,$au,$agence);
        $commerciaux=DB::table('commerciaux')->where('societe_id',$societe)->orderBy('nom')->get(['id','nom','actif']);
        $agences=DB::table('agences')->where('societe_id',$societe)->orderBy('nom')->get(['id','nom']);
        $peutAdministrer=Acces::administrer($request->user());
        $journal=$peutAdministrer ? DB::table('journal_performance_021k')
            ->where('societe_id',$societe)->orderByDesc('id')->limit(20)
            ->get(['action','objet_type','objet_id','created_by','created_at']) : collect();
        return view('commercial021k.index',compact('bilan','commerciaux','agences','peutAdministrer','du','au','agence','journal'));
    }

    public function commercial(Request $request, PerformanceCommerciale021K $service): RedirectResponse
    {
        $s=$this->societe($request,true);
        $d=$request->validate([
            'nom'=>['required','string','max:100',Rule::unique('commerciaux','nom')->where('societe_id',$s)],
        ]);
        $service->creerCommercial($s,trim($d['nom']),(int)$request->user()->id);
        return back()->with('succes','Commercial ajouté à la société active.');
    }

    public function objectif(Request $request, PerformanceCommerciale021K $service): RedirectResponse
    {
        $s=$this->societe($request,true);
        $d=$request->validate([
            'commercial_id'=>['required','integer','min:1'],
            'periode'=>['required','regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'objectif_proformas_ht'=>['required','numeric','decimal:0,2','between:0,9999999999999.99'],
            'objectif_contrats'=>['required','integer','min:0','max:1000000'],
            'objectif_visites'=>['required','integer','min:0','max:1000000'],
        ]);
        $service->objectif($s,$d,(int)$request->user()->id);
        return back()->with('succes','Objectif mensuel enregistré.');
    }

    public function attribution(Request $request, PerformanceCommerciale021K $service): RedirectResponse
    {
        $s=$this->societe($request,true);
        $d=$request->validate([
            'commercial_id'=>['required','integer','min:1'],
            'source_type'=>['required',Rule::in(['prospect','opportunite','devis','proforma','contrat'])],
            'source_id'=>['required','integer','min:1'],
        ]);
        $service->affecter($s,$d['source_type'],(int)$d['source_id'],(int)$d['commercial_id'],(int)$request->user()->id);
        return back()->with('succes','Attribution enregistrée avec trace de modification.');
    }
}
