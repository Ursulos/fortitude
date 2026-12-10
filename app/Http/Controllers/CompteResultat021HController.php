<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\CompteResultat021H;
use App\Support\AccesTresorerie;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class CompteResultat021HController extends Controller
{
    private function societe(Request $request,bool $ecrire=false): int
    {
        abort_unless($ecrire ? AccesTresorerie::ecrire($request->user()) : AccesTresorerie::voir($request->user()),403);
        return SocieteActive::id($request->user());
    }

    private function annee(Request $request): int
    {
        $valides=$request->validate(['annee'=>['nullable','integer','between:2020,2100']]);
        return (int)($valides['annee']??now()->year);
    }

    public function index(Request $request,CompteResultat021H $service): View
    {
        $societe=$this->societe($request); $annee=$this->annee($request);
        $bilan=$service->lire($societe,$annee);
        $lignes=DB::table('ecritures_resultat_021h')->where('societe_id',$societe)
            ->whereBetween('date_comptable',[sprintf('%04d-01-01',$annee),sprintf('%04d-12-31',$annee)])
            ->orderByDesc('date_comptable')->orderByDesc('id')->paginate(20)->withQueryString();
        $peutEcrire=AccesTresorerie::ecrire($request->user());
        $fournisseurs= $peutEcrire ? DB::table('fournisseurs_factures')->where('societe_id',$societe)
            ->whereBetween('date_facture',[sprintf('%04d-01-01',$annee),sprintf('%04d-12-31',$annee)])
            ->orderByDesc('date_facture')->limit(100)->get(['id','reference','fournisseur']) : collect();
        $avoirs=$peutEcrire ? DB::table('avoirs')->where('societe_id',$societe)
            ->whereBetween('date_avoir',[sprintf('%04d-01-01',$annee),sprintf('%04d-12-31',$annee)])
            ->orderByDesc('date_avoir')->limit(100)->get(['id','numero']) : collect();
        $maxGraph=1.0;
        foreach($bilan['mois'] as $m) {
            $maxGraph=max($maxGraph,(float)$m['ventes']+(float)$m['autres'],(float)$m['charges']+(float)$m['reductions']);
        }
        return view('resultats021h.index',compact('bilan','lignes','annee','peutEcrire','fournisseurs','avoirs','maxGraph'));
    }

    public function groupe(Request $request,CompteResultat021H $service): View
    {
        abort_unless(in_array((string)$request->user()->acces_groupe,['lecture','complet'],true),403);
        abort_unless(AccesTresorerie::voir($request->user()),403);
        $annee=$this->annee($request);
        $societes=DB::table('societes')->orderBy('nom')->get(['id','nom','code','actif']);
        $rapports=[];
        foreach($societes as $societe) { $rapports[(int)$societe->id]=$service->lire((int)$societe->id,$annee); }
        return view('resultats021h.groupe',compact('annee','societes','rapports'));
    }

    public function store(Request $request,CompteResultat021H $service): RedirectResponse
    {
        $societe=$this->societe($request,true);
        $data=$request->validate([
            'date_comptable'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'reference'=>['required','string','max:80',Rule::unique('ecritures_resultat_021h','reference')->where('societe_id',$societe)],
            'type'=>['required',Rule::in(['charge','autre_produit','reduction_ventes_ht'])],
            'categorie'=>['required','string','max:40'],
            'libelle'=>['required','string','max:200'],
            'montant_ht'=>['required','numeric','decimal:0,2','gt:0','max:9999999999999.99'],
            'reference_piece'=>['nullable','string','max:120'],
            'source_type'=>['required',Rule::in(['aucune','facture_fournisseur','avoir_client'])],
            'source_id'=>['nullable','integer','min:1'],
        ]);
        $service->enregistrer($societe,$data,(int)$request->user()->id);
        return redirect()->route('resultats021h.index',['annee'=>substr($data['date_comptable'],0,4)])
            ->with('succes','Écriture de gestion enregistrée. Le résultat reste provisoire.');
    }

    public function annuler(Request $request,int $ecriture,CompteResultat021H $service): RedirectResponse
    {
        $societe=$this->societe($request,true);
        $data=$request->validate(['motif_annulation'=>['required','string','min:5','max:200']]);
        $service->annuler($societe,$ecriture,(int)$request->user()->id,$data['motif_annulation']);
        return back()->with('succes','Écriture annulée, historique conservé.');
    }
}
