<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\GererFacturesFournisseurs;
use App\Http\Requests\CreerFactureFournisseurRequest;
use App\Http\Requests\EnregistrerPaiementFournisseurRequest;
use App\Models\FactureFournisseur;
use App\Services\SituationFournisseurs;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class FournisseurController extends Controller
{
    public function index(Request $request, SituationFournisseurs $situation): View
    {
        Gate::authorize('viewAny', FactureFournisseur::class);
        $filtres = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'statut' => ['nullable', Rule::in(['solde', 'en_retard', 'echeance_proche', 'a_jour'])],
            'agence_id' => ['nullable', 'integer'],
        ]);
        $societe = SocieteActive::id($request->user());
        $aujourdhui = now()->toDateString();
        $q = trim((string) ($filtres['q'] ?? ''));
        $statut = (string) ($filtres['statut'] ?? '');
        $agenceId = isset($filtres['agence_id']) ? (int) $filtres['agence_id'] : null;
        $base = $situation->requete($societe, $aujourdhui);

        // Les indicateurs portent sur toute la société (sans filtres de liste).
        $totaux = DB::query()->fromSub($base, 't')->selectRaw(
            "COUNT(*) AS nombre, COALESCE(SUM(montant_ttc),0) AS ttc, "
            ."COALESCE(SUM(montant_paye),0) AS paye, COALESCE(SUM(reste_payer),0) AS reste, "
            ."COALESCE(SUM(CASE WHEN statut = 'en_retard' THEN reste_payer ELSE 0 END),0) AS retard, "
            ."COALESCE(SUM(CASE WHEN statut = 'echeance_proche' THEN reste_payer ELSE 0 END),0) AS proche"
        )->first();

        $factures = DB::query()->fromSub($base, 't')
            ->when($statut !== '', static fn ($r) => $r->where('statut', $statut))
            ->when($agenceId !== null, static fn ($r) => $r->where('agence_id', $agenceId))
            ->when($q !== '', static fn ($r) => $r->where(static function ($s) use ($q): void {
                $s->where('reference', 'like', '%'.$q.'%')
                    ->orWhere('fournisseur', 'like', '%'.$q.'%');
            }))
            ->orderBy('echeance')->orderByDesc('id')->paginate(20)->withQueryString();

        $agences = DB::table('agences')->where('societe_id', $societe)
            ->orderBy('nom')->get(['id', 'code', 'nom']);
        return view('fournisseurs.index', compact('factures', 'totaux', 'agences', 'q', 'statut', 'agenceId'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', FactureFournisseur::class);
        $societe = SocieteActive::id($request->user());
        $parametres = DB::table('societes')->where('id', $societe)
            ->first(['delai_fournisseur_jours', 'alerte_fournisseur_jours']);
        $agences = DB::table('agences')->where('societe_id', $societe)->where('actif', 1)
            ->orderBy('nom')->get(['id', 'code', 'nom']);
        return view('fournisseurs.create', compact('parametres', 'agences'));
    }

    public function store(CreerFactureFournisseurRequest $request, GererFacturesFournisseurs $gestion): RedirectResponse
    {
        $facture = $gestion->creer($request->validated());
        return redirect()->route('fournisseurs.show', $facture)->with('succes', 'Facture fournisseur créée.');
    }

    public function show(FactureFournisseur $factureFournisseur, Request $request, SituationFournisseurs $situation): View
    {
        Gate::authorize('view', $factureFournisseur);
        $societe = SocieteActive::id($request->user());
        $calcul = DB::query()->fromSub($situation->requete($societe, now()->toDateString()), 't')
            ->where('id', $factureFournisseur->id)->first();
        abort_if($calcul === null, 404);
        return view('fournisseurs.show', compact('factureFournisseur', 'calcul'));
    }

    public function payer(
        EnregistrerPaiementFournisseurRequest $request,
        FactureFournisseur $factureFournisseur,
        GererFacturesFournisseurs $gestion
    ): RedirectResponse {
        $gestion->enregistrerPaiement($factureFournisseur, $request->validated());
        return redirect()->route('fournisseurs.show', $factureFournisseur)
            ->with('succes', 'Paiement ajouté au cumul réglé.');
    }
}
