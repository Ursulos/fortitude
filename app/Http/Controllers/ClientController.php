<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\GererClient;
use App\Actions\ImporterClientsCsv;
use App\Http\Requests\EnregistrerClientRequest;
use App\Http\Requests\ImporterClientsRequest;
use App\Http\Requests\ModifierClientRequest;
use App\Models\Client;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class ClientController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Client::class);
        $texteRecherche = $request->query('q', '');
        $recherche = is_string($texteRecherche) ? trim($texteRecherche) : '';
        $societe = SocieteActive::id($request->user());
        $request->validate([
            'agence_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('agences', 'id')->where('societe_id', $societe)],
        ]);
        $filtreAgence = $request->filled('agence_id') ? (int) $request->query('agence_id') : null;
        $agences = DB::table('agences')->where('societe_id', $societe)->orderBy('code')->get(['id', 'code', 'nom', 'actif']);
        $clients = Client::query()
            ->leftJoin('agences as a', static function ($join): void {
                $join->on('a.id', '=', 'clients.agence_id')
                    ->on('a.societe_id', '=', 'clients.societe_id');
            })
            ->select('clients.*', 'a.code as agence_code', 'a.nom as agence_nom')
            ->when($recherche !== '', static function ($query) use ($recherche): void {
                $query->where(static function ($sousRequete) use ($recherche): void {
                    $sousRequete->where('clients.nom', 'like', '%'.$recherche.'%')
                        ->orWhere('clients.code', 'like', '%'.$recherche.'%');
                });
            })
            ->when($filtreAgence !== null, static function ($query) use ($filtreAgence): void {
                $query->where('clients.agence_id', $filtreAgence);
            })
            ->orderBy('clients.nom')
            ->paginate(20)
            ->withQueryString();

        return view('clients.index', compact('clients', 'recherche', 'agences', 'filtreAgence'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Client::class);
        return view('clients.create', ['agences' => $this->agences($request)]);
    }

    public function store(EnregistrerClientRequest $request, GererClient $gestion): RedirectResponse
    {
        $client = $gestion->creer($request->validated());
        return redirect()->route('clients.show', $client)->with('succes', 'Client créé.');
    }

    public function show(Client $client): View
    {
        Gate::authorize('view', $client);
        return view('clients.show', compact('client'));
    }

    public function edit(Request $request, Client $client): View
    {
        Gate::authorize('update', $client);
        return view('clients.edit', ['client' => $client, 'agences' => $this->agences($request)]);
    }

    public function update(ModifierClientRequest $request, Client $client, GererClient $gestion): RedirectResponse
    {
        $gestion->modifier($client, $request->validated());
        return redirect()->route('clients.show', $client)->with('succes', 'Client modifié.');
    }

    public function importer(): View
    {
        Gate::authorize('import', Client::class);
        return view('clients.import');
    }

    public function importerFichier(ImporterClientsRequest $request, ImporterClientsCsv $importeur): View
    {
        $resultat = $importeur->executer($request->file('fichier'));
        return view('clients.rapport-import', compact('resultat'));
    }

    /** @return array<int, string> */
    private function agences(Request $request): array
    {
        return DB::table('agences')
            ->where('societe_id', SocieteActive::id($request->user()))
            ->where('actif', 1)
            ->orderBy('code')
            ->get(['id', 'code', 'nom'])
            ->mapWithKeys(static fn (object $agence): array => [
                (int) $agence->id => $agence->code.' — '.($agence->nom ?? 'Sans libellé'),
            ])
            ->all();
    }
}
