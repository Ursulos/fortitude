<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreerPieceComptable;
use App\Http\Requests\CreerFactureRequest;
use App\Models\Client;
use App\Models\Encaissement;
use App\Models\Facture;
use App\Models\Avoir;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class FactureController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Facture::class);
        $filtres = $request->validate([
            'annee' => ['nullable', 'integer', 'between:2000,2100'],
            'q' => ['nullable', 'string', 'max:100'],
            'statut' => ['nullable', 'in:en_retard,en_cours,a_echoir,soldee,credit_client,a_verifier'],
        ]);
        $societe = SocieteActive::id($request->user());
        $annee = (int) ($filtres['annee'] ?? date('Y'));
        $q = trim((string) ($filtres['q'] ?? ''));
        $statut = (string) ($filtres['statut'] ?? '');
        $factures = DB::table('v_factures_calc as v')
            ->join('factures as f', static function ($join): void {
                $join->on('f.id', '=', 'v.id')->on('f.societe_id', '=', 'v.societe_id');
            })
            ->join('clients as c', static function ($join): void {
                $join->on('c.id', '=', 'v.client_id')->on('c.societe_id', '=', 'v.societe_id');
            })
            ->where('v.societe_id', $societe)
            ->whereYear('v.date_facture', $annee)
            ->when($statut !== '', static fn ($requete) => $requete->where('v.statut', $statut))
            ->when($q !== '', static fn ($requete) => $requete->where(static function ($sous) use ($q): void {
                $sous->where('v.numero', 'like', '%'.$q.'%')->orWhere('c.nom', 'like', '%'.$q.'%');
            }))
            ->select(['v.*', 'c.nom as client_nom'])
            ->orderByDesc('v.date_facture')->orderByDesc('v.id')
            ->paginate(20)->withQueryString();
        return view('factures.index', compact('factures', 'annee', 'q', 'statut'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Facture::class);
        $societe = SocieteActive::id($request->user());
        $clients = Client::query()->where('actif', 1)->orderBy('nom')->get(['id', 'code', 'nom']);
        $parametres = DB::table('societes')->where('id', $societe)->first(['tva_taux', 'delai_client_jours']);
        $numeroPropose = $request->query('numero', '');
        $numeroPropose = is_string($numeroPropose) ? mb_substr($numeroPropose, 0, 50) : '';
        return view('factures.create', compact('clients', 'parametres', 'numeroPropose'));
    }

    public function store(CreerFactureRequest $request, CreerPieceComptable $gestion): RedirectResponse
    {
        $facture = $gestion->facture($request->validated());
        return redirect()->route('factures.show', $facture)->with('succes', 'Facture créée.');
    }

    public function show(Request $request, Facture $facture): View
    {
        Gate::authorize('view', $facture);
        $societe = SocieteActive::id($request->user());
        $calcul = DB::table('v_factures_calc')
            ->where('societe_id', $societe)->where('id', $facture->id)->first();
        abort_if($calcul === null, 404);
        $client = Client::query()->findOrFail($facture->client_id);
        $encaissements = Encaissement::query()->where('numero_facture', $facture->numero)
            ->orderByDesc('date_encaissement')->get();
        $avoirs = Avoir::query()->where('facture_numero', $facture->numero)
            ->orderByDesc('date_avoir')->get();
        return view('factures.show', compact('facture', 'client', 'calcul', 'encaissements', 'avoirs'));
    }
}
