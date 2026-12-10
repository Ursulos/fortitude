<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\GererReclamations;
use App\Http\Requests\AjouterEchangeReclamationRequest;
use App\Http\Requests\ChangerStatutReclamationRequest;
use App\Http\Requests\CreerReclamationRequest;
use App\Models\Client;
use App\Models\Reclamation;
use App\Support\SocieteActive;
use App\Support\StatutsReclamation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class ReclamationController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Reclamation::class);
        $filtres = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'statut' => ['nullable', Rule::in(array_keys(StatutsReclamation::LIBELLES))],
        ]);
        $societe = SocieteActive::id($request->user());
        $q = trim((string) ($filtres['q'] ?? ''));
        $statut = (string) ($filtres['statut'] ?? '');

        $reclamations = Reclamation::query()->with('client')
            ->when($statut !== '', static fn ($requete) => $requete->where('statut', $statut))
            ->when($q !== '', static fn ($requete) => $requete->where(static function ($r) use ($q): void {
                $r->where('motif', 'like', '%'.$q.'%')
                    ->orWhere('facture_numero', 'like', '%'.$q.'%')
                    ->orWhereHas('client', static fn ($c) => $c
                        ->where('nom', 'like', '%'.$q.'%')->orWhere('code', 'like', '%'.$q.'%'));
            }))
            ->orderByDesc('date_reclamation')->orderByDesc('id')
            ->paginate(20)->withQueryString();

        $totaux = DB::table('reclamations')->where('societe_id', $societe)
            ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN statut IN (?, ?) THEN 1 ELSE 0 END) AS ouvertes', ['ouverte','en_cours'])
            ->first();
        return view('reclamations.index', compact('reclamations', 'totaux', 'q', 'statut'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Reclamation::class);
        $clients = Client::query()->where('actif', 1)->orderBy('nom')->get(['id', 'code', 'nom']);
        $clientId = $request->query('client_id');
        return view('reclamations.create', compact('clients', 'clientId'));
    }

    public function store(CreerReclamationRequest $request, GererReclamations $gestion): RedirectResponse
    {
        $reclamation = $gestion->creer($request->validated());
        return redirect()->route('reclamations.show', $reclamation)
            ->with('succes', 'Réclamation enregistrée.');
    }

    public function show(Reclamation $reclamation): View
    {
        Gate::authorize('view', $reclamation);
        $reclamation->load(['client', 'echanges']);
        return view('reclamations.show', compact('reclamation'));
    }

    public function changerStatut(
        ChangerStatutReclamationRequest $request, Reclamation $reclamation,
        GererReclamations $gestion
    ): RedirectResponse {
        $gestion->changerStatut($reclamation, (string) $request->validated('statut'));
        return redirect()->route('reclamations.show', $reclamation)
            ->with('succes', 'Statut mis à jour.');
    }

    public function ajouterEchange(
        AjouterEchangeReclamationRequest $request, Reclamation $reclamation,
        GererReclamations $gestion
    ): RedirectResponse {
        $gestion->ajouterEchange($reclamation, $request->validated());
        return redirect()->route('reclamations.show', $reclamation)
            ->with('succes', 'Échange ajouté à l’historique.');
    }
}
