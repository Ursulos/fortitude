<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\RapprochementBancaire021G;
use App\Support\AccesTresorerie;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class RapprochementBancaire021GController extends Controller
{
    private function contexte(Request $request): int
    {
        abort_unless(AccesTresorerie::voir($request->user()),403);
        return SocieteActive::id($request->user());
    }

    private function ecriture(Request $request): int
    {
        abort_unless(AccesTresorerie::ecrire($request->user()),403);
        return SocieteActive::id($request->user());
    }

    public function index(Request $request,RapprochementBancaire021G $service): View
    {
        $s=$this->contexte($request);
        $comptes=DB::table('comptes')->where('societe_id',$s)->orderBy('libelle')->get(['id','libelle','type','actif']);
        $bilan=[];
        foreach($comptes as $compte) { $bilan[(int)$compte->id]=$service->bilan($s,(int)$compte->id); }
        $virements=DB::table('virements_internes_021g as v')
            ->join('comptes as cs',function ($j):void {
                $j->on('cs.id','=','v.compte_source_id')->on('cs.societe_id','=','v.societe_id');
            })->join('comptes as cd',function ($j):void {
                $j->on('cd.id','=','v.compte_destination_id')->on('cd.societe_id','=','v.societe_id');
            })->where('v.societe_id',$s)->select('v.*','cs.libelle as origine','cd.libelle as destination')
            ->orderByDesc('v.date_virement')->orderByDesc('v.id')->limit(20)->get();
        $peutEcrire=AccesTresorerie::ecrire($request->user());
        return view('tresorerie.rapprochement021g.index',compact('comptes','bilan','virements','peutEcrire'));
    }

    public function voirCompte(Request $request,int $compte,RapprochementBancaire021G $service): View
    {
        $s=$this->contexte($request); $c=$service->compte($s,$compte);
        $bilan=$service->bilan($s,$compte);
        $lignes=DB::table('lignes_releve_021g')->where('societe_id',$s)->where('compte_id',$compte)
            ->orderByDesc('date_operation')->orderByDesc('id')->paginate(20);
        $propositions=$service->propositions($s,$compte);
        $peutEcrire=AccesTresorerie::ecrire($request->user());
        return view('tresorerie.rapprochement021g.compte',compact('c','compte','bilan','lignes','propositions','peutEcrire'));
    }

    public function ouverture(Request $request,int $compte,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $data=$request->validate([
            'date_ouverture'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'solde'=>['required','numeric','decimal:0,2','between:-999999999999999.99,999999999999999.99'],
        ]);
        $service->enregistrerOuverture($s,$compte,$data,$request->user()->id);
        return back()->with('succes','Solde d’ouverture enregistré. Il est désormais verrouillé pour protéger les rapprochements.');
    }

    public function virement(Request $request,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $data=$request->validate([
            'compte_source_id'=>['required','integer',Rule::exists('comptes','id')->where('societe_id',$s)],
            'compte_destination_id'=>['required','integer','different:compte_source_id',Rule::exists('comptes','id')->where('societe_id',$s)],
            'date_virement'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'montant'=>['required','numeric','decimal:0,2','gt:0','max:9999999999999.99'],
            'reference'=>['required','string','max:80',Rule::unique('virements_internes_021g','reference')->where('societe_id',$s)],
        ]);
        $service->enregistrerVirement($s,$data,$request->user()->id);
        return back()->with('succes','Virement interne enregistré : mouvement neutre à l’échelle de la société.');
    }

    public function annulerVirement(Request $request,int $virement,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $service->annulerVirement($s,$virement,$request->user()->id);
        return back()->with('succes','Virement annulé, historique conservé.');
    }

    public function relever(Request $request,int $compte,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $data=$request->validate([
            'date_operation'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'sens'=>['required',Rule::in(['debit','credit'])],
            'montant'=>['required','numeric','decimal:0,2','gt:0','max:9999999999999.99'],
            'reference'=>['required','string','max:100'],
            'libelle'=>['required','string','max:200'],
            'solde_apres'=>['nullable','numeric','decimal:0,2','between:-999999999999999.99,999999999999999.99'],
        ]);
        $service->ajouterLigne($s,$compte,$data,$request->user()->id);
        return back()->with('succes','Ligne de relevé enregistrée, sans effet sur le solde calculé.');
    }

    public function rapprocher(Request $request,int $compte,int $ligne,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $data=$request->validate([
            'source_type'=>['required',Rule::in(['encaissement','decaissement','virement_entree','virement_sortie'])],
            'source_id'=>['required','integer','min:1'],
        ]);
        $service->rapprochement($s,$compte,$ligne,$data['source_type'],(int)$data['source_id'],$request->user()->id);
        return back()->with('succes','Ligne rapprochée et journalisée.');
    }

    public function dissocier(Request $request,int $compte,int $ligne,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $service->dissocier($s,$compte,$ligne,$request->user()->id);
        return back()->with('succes','Rapprochement dissocié, opération d’origine inchangée.');
    }

    public function annulerLigne(Request $request,int $compte,int $ligne,RapprochementBancaire021G $service): RedirectResponse
    {
        $s=$this->ecriture($request);
        $service->annulerLigne($s,$compte,$ligne,$request->user()->id);
        return back()->with('succes','Ligne annulée avec historique.');
    }
}
