<?php
declare(strict_types=1);
namespace App\Http\Controllers;
use App\Actions\GestionContrats;
use App\Http\Requests\CreerContratRequest;
use App\Models\ContratClient;
use App\Models\EcheanceContrat;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
final class ContratClientController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ContratClient::class);
        $societe = SocieteActive::id($request->user());
        $contrats = ContratClient::query()->orderByDesc('id')->paginate(20);
        $references = DB::table('clients')->where('societe_id', $societe)->pluck('nom', 'id');
        $echeances = EcheanceContrat::query()->whereIn('statut', ['planifiee', 'prete_a_controler'])
            ->orderBy('date_prevue')->limit(40)->get();
        return view('contrats.index', compact('contrats', 'references', 'echeances'));
    }
    public function create(Request $request): View
    {
        Gate::authorize('create', ContratClient::class);
        $societe = SocieteActive::id($request->user());
        $clients = DB::table('clients')->where('societe_id', $societe)->orderBy('nom')->get(['id', 'code', 'nom']);
        $sites = DB::table('sites_clients')->where('societe_id', $societe)->orderBy('nom')->get(['id', 'client_id', 'nom']);
        $proformas = DB::table('proformas')->where('societe_id', $societe)->orderByDesc('date_validation')
            ->limit(200)->get(['id', 'client_id', 'numero_proforma', 'date_validation']);
        $opportunites = DB::table('opportunites')->where('societe_id', $societe)->orderByDesc('id')
            ->limit(200)->get(['id', 'titre']);
        return view('contrats.create', compact('clients', 'sites', 'proformas', 'opportunites'));
    }
    public function store(CreerContratRequest $request, GestionContrats $gestion): RedirectResponse
    {
        $contrat = $gestion->creer($request->validated());
        return redirect()->route('contrats.show', $contrat)->with('succes', 'Contrat créé en brouillon.');
    }
    public function show(ContratClient $contrat): View
    {
        Gate::authorize('view', $contrat);
        $echeances = EcheanceContrat::query()->where('contrat_id', $contrat->id)
            ->orderBy('numero_periode')->paginate(30);
        $client = DB::table('clients')->where('societe_id', $contrat->societe_id)
            ->where('id', $contrat->client_id)->first(['id', 'code', 'nom']);
        $proforma = $contrat->proforma_id === null ? null : DB::table('proformas')
            ->where('societe_id', $contrat->societe_id)->where('id', $contrat->proforma_id)
            ->first(['id', 'numero_proforma', 'date_validation']);
        return view('contrats.show', compact('contrat', 'echeances', 'client', 'proforma'));
    }
    public function statut(Request $request, ContratClient $contrat, GestionContrats $gestion): RedirectResponse
    {
        Gate::authorize('update', $contrat);
        $donnees = $request->validate(['statut' => ['required', Rule::in(['actif', 'suspendu', 'clos'])]]);
        $gestion->changerStatut($contrat, $donnees['statut']);
        return redirect()->route('contrats.show', $contrat)->with('succes', 'Statut du contrat mis à jour.');
    }
    public function planifier(ContratClient $contrat, GestionContrats $gestion): RedirectResponse
    {
        Gate::authorize('update', $contrat);
        $ajoutees = $gestion->planifier($contrat);
        return redirect()->route('contrats.show', $contrat)
            ->with('succes', $ajoutees.' échéance(s) prévisionnelle(s) ajoutée(s), sans facture comptable.');
    }
    public function preparer(ContratClient $contrat, EcheanceContrat $echeance, GestionContrats $gestion): RedirectResponse
    {
        Gate::authorize('update', $contrat);
        abort_unless((int)$echeance->contrat_id === (int)$contrat->id, 404);
        $gestion->preparer($contrat, $echeance);
        return redirect()->route('contrats.show', $contrat)
            ->with('succes', 'Échéance prête pour le contrôle humain ; aucune facture émise.');
    }
}
