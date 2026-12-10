<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\EnregistrerEquipement028Request;
use App\Http\Requests\ReinstallerEquipement028Request;
use App\Http\Requests\StatutEquipement028Request;
use App\Models\Equipement028;
use App\Services\ParcEquipements028;
use App\Support\AccesOperations;
use App\Support\AccesStock021I;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class ParcEquipements028Controller extends Controller
{
    public function index(Request $request, ParcEquipements028 $parc): View
    {
        abort_unless(AccesOperations::voir($request->user()), 403);
        $f = $request->validate([
            'client_id' => ['nullable', 'integer'],
            'statut' => ['nullable', Rule::in(array_keys(ParcEquipements028::STATUTS))],
            'categorie' => ['nullable', Rule::in(array_keys(ParcEquipements028::CATEGORIES))],
            'garantie' => ['nullable', Rule::in(['sous', 'bientot', 'expiree'])],
            'q' => ['nullable', 'string', 'max:60'],
        ]);
        $societe = SocieteActive::id($request->user());
        return view('exploitation028.parc_index', [
            'equipements' => $parc->liste($f)->paginate(25)->withQueryString(), 'filtres' => $f, 'indicateurs' => $parc->indicateurs(),
            'clients' => DB::table('clients')->where('societe_id', $societe)->orderBy('nom')->limit(500)->get(['id', 'nom']),
            'peutEcrire' => AccesOperations::ecrire($request->user()),
            'peutReprise' => AccesOperations::ecrire($request->user()) && AccesStock021I::voir($request->user())
                && ModulesSocietes022::autoriseDansSociete($request->user(), $societe, 'stock', false),
        ]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesOperations::ecrire($request->user()), 403);
        return view('exploitation028.parc_formulaire', $this->listes($request) + ['equipement' => null,
            'valeurs' => ['date_installation' => now()->toDateString(), 'categorie' => 'autre', 'client_id' => $request->integer('client') ?: null]]);
    }

    public function store(EnregistrerEquipement028Request $request, ParcEquipements028 $parc): RedirectResponse
    {
        $e = $parc->creer($request->user(), $request->validated());
        return redirect()->route('operations.parc.show', $e->id)->with('succes', 'Équipement enregistré au parc.');
    }

    public function show(Request $request, int $equipement, ParcEquipements028 $parc): View
    {
        abort_unless(AccesOperations::voir($request->user()), 403);
        $e = $parc->liste([])->where('equipements_028.id', $equipement)->firstOrFail();
        $societe = SocieteActive::id($request->user());
        return view('exploitation028.parc_fiche', $this->listes($request) + [
            'equipement' => $e, 'historique' => $parc->historique($equipement), 'peutEcrire' => AccesOperations::ecrire($request->user()),
            'article' => $e->article_id === null ? null : DB::table('articles')->where('societe_id', $societe)->where('id', $e->article_id)->value('designation'),
        ]);
    }

    public function edit(Request $request, int $equipement): View
    {
        abort_unless(AccesOperations::ecrire($request->user()), 403);
        $e = Equipement028::query()->findOrFail($equipement);
        return view('exploitation028.parc_formulaire', $this->listes($request) + ['equipement' => $e, 'valeurs' => $e->getAttributes()]);
    }

    public function update(EnregistrerEquipement028Request $request, int $equipement, ParcEquipements028 $parc): RedirectResponse
    {
        $parc->modifier($request->user(), $equipement, $request->validated());
        return redirect()->route('operations.parc.show', $equipement)->with('succes', 'Fiche équipement mise à jour.');
    }

    public function statut(StatutEquipement028Request $request, int $equipement, ParcEquipements028 $parc): RedirectResponse
    {
        $parc->changerStatut($request->user(), $equipement, (string) $request->validated('statut'), (string) ($request->validated('note') ?? ''));
        return redirect()->route('operations.parc.show', $equipement)->with('succes', 'État de l’équipement enregistré.');
    }

    public function reinstaller(ReinstallerEquipement028Request $request, int $equipement, ParcEquipements028 $parc): RedirectResponse
    {
        $parc->reinstaller($request->user(), $equipement, $request->validated());
        return redirect()->route('operations.parc.show', $equipement)->with('succes', 'Équipement réinstallé.');
    }

    public function reprise(Request $request, ParcEquipements028 $parc): RedirectResponse
    {
        $r = $parc->reprendreDepuisStock($request->user());
        return redirect()->route('operations.parc.index')->with('succes', sprintf('Reprise du stock : %d équipement(s) ajouté(s), %d déjà au parc.', $r['crees'], $r['existants']));
    }

    /** @return array<string, mixed> */
    private function listes(Request $request): array
    {
        $s = SocieteActive::id($request->user());
        return [
            'clients' => DB::table('clients')->where('societe_id', $s)->orderBy('nom')->limit(500)->get(['id', 'nom']),
            'sites' => DB::table('sites_clients as si')->join('clients as c', 'c.id', '=', 'si.client_id')->where('si.societe_id', $s)
                ->orderBy('c.nom')->orderBy('si.nom')->limit(1000)->get(['si.id', 'si.nom', 'si.client_id', 'c.nom as client_nom']),
            'contrats' => DB::table('contrats_clients')->where('societe_id', $s)->orderBy('reference')->limit(1000)->get(['id', 'reference', 'client_id', 'objet']),
            'articles' => DB::table('articles')->where('societe_id', $s)->where('actif', 1)->orderBy('designation')->limit(1000)->get(['id', 'reference', 'designation']),
            'categories' => ParcEquipements028::CATEGORIES, 'statuts' => ParcEquipements028::STATUTS, 'evenements' => ParcEquipements028::EVENEMENTS,
        ];
    }
}
