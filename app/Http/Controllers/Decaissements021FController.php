<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\CreerDecaissement021FRequest;
use App\Services\JournalDecaissements021F;
use App\Services\SyntheseTresorerie021F;
use App\Support\AccesTresorerie;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Decaissements021FController extends Controller
{
    public function index(Request $request, SyntheseTresorerie021F $synthese): View
    {
        abort_unless(AccesTresorerie::voir($request->user()),403);
        $filtres = $request->validate([
            'du'=>['nullable','date_format:Y-m-d'],
            'au'=>['nullable','date_format:Y-m-d','after_or_equal:du'],
        ]);
        $du = $filtres['du'] ?? now()->startOfMonth()->toDateString();
        $au = $filtres['au'] ?? now()->toDateString();
        if ($du > $au || CarbonImmutable::parse($du)->diffInDays(CarbonImmutable::parse($au)) > 366) {
            throw ValidationException::withMessages(['periode'=>'Sélectionner une période de 366 jours maximum.']);
        }
        $societe = SocieteActive::id($request->user());
        $rapport = $synthese->lire($societe,$du,$au);
        $lignes = DB::table('decaissements_021f as d')
            ->leftJoin('comptes as c', function ($j): void {
                $j->on('c.id','=','d.compte_id')->on('c.societe_id','=','d.societe_id');
            })
            ->where('d.societe_id',$societe)
            ->whereBetween('d.date_paiement',[$du,$au])
            ->select(['d.id','d.reference','d.date_paiement','d.beneficiaire',
                'd.libelle','d.categorie','d.montant','d.mode_paiement',
                'd.reference_piece','d.fournisseur_facture_id','d.statut','c.libelle AS compte'])
            ->orderByDesc('d.date_paiement')->orderByDesc('d.id')
            ->paginate(15)->withQueryString();
        $comptes = DB::table('comptes')->where('societe_id',$societe)
            ->where('actif',1)->orderBy('libelle')->get(['id','libelle','type']);
        $fournisseurs = DB::table('fournisseurs_factures')->where('societe_id',$societe)
            ->orderByDesc('date_facture')->limit(100)->get(['id','reference','fournisseur']);
        $peutEcrire = AccesTresorerie::ecrire($request->user());
        return view('tresorerie.decaissements021f', compact(
            'du','au','rapport','lignes','comptes','fournisseurs','peutEcrire'
        ));
    }

    public function store(CreerDecaissement021FRequest $request, JournalDecaissements021F $journal): RedirectResponse
    {
        $journal->creer($request->validated());
        return redirect()->route('tresorerie021f.index')->with('succes','Décaissement enregistré.');
    }

    public function annuler(Request $request, int $decaissement, JournalDecaissements021F $journal): RedirectResponse
    {
        abort_unless(AccesTresorerie::ecrire($request->user()),403);
        $journal->annuler($decaissement);
        return redirect()->route('tresorerie021f.index')->with('succes','Décaissement annulé avec traçabilité.');
    }
}
