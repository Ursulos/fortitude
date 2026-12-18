<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GestionGarde030Request;
use App\Models\Vehicule033;
use App\Services\VehiculesGarde033;
use App\Support\AccesGardiennage030;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class VehiculesGarde033Controller extends Controller
{
    private const CHAMPS = ['immatriculation', 'libelle', 'type', 'kilometrage', 'assurance_jusqu_au', 'visite_technique_jusqu_au', 'entretien_prevu_le',
        'entretien_prevu_km', 'observations'];

    public function index(Request $request, VehiculesGarde033 $vehicules): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(VehiculesGarde033::STATUTS))], 'type' => ['nullable', Rule::in(array_keys(VehiculesGarde033::TYPES))],
            'q' => ['nullable', 'string', 'max:60']]);
        $liste = $vehicules->liste($f)->paginate(30)->withQueryString();
        $alertes = [];
        foreach ($liste as $v) {
            $alertes[$v->id] = $vehicules->alertes($v);
        }

        return view('gardiennage033.vehicules', ['vehicules' => $liste, 'alertes' => $alertes, 'filtres' => $f, 'types' => VehiculesGarde033::TYPES, 'statuts' => VehiculesGarde033::STATUTS,
            'peutGerer' => AccesGardiennage030::gerer($request->user()), 'peutPlanifier' => AccesGardiennage030::planifier($request->user())]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);

        return view('gardiennage033.vehicule_formulaire', ['vehicule' => null, 'valeurs' => ['type' => 'patrouille', 'kilometrage' => 0], 'types' => VehiculesGarde033::TYPES]);
    }

    public function store(GestionGarde030Request $request, VehiculesGarde033 $vehicules): RedirectResponse
    {
        $v = $vehicules->creer($request->user(), $request->only(self::CHAMPS));

        return redirect()->route('operations.garde.vehicules')->with('succes', 'Véhicule '.$v->immatriculation.' enregistré.');
    }

    public function edit(Request $request, int $vehicule): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        $v = Vehicule033::query()->findOrFail($vehicule);

        return view('gardiennage033.vehicule_formulaire', ['vehicule' => $v, 'valeurs' => $v->getAttributes(), 'types' => VehiculesGarde033::TYPES]);
    }

    public function update(GestionGarde030Request $request, int $vehicule, VehiculesGarde033 $vehicules): RedirectResponse
    {
        $vehicules->modifier($request->user(), $vehicule, $request->only(self::CHAMPS));

        return redirect()->route('operations.garde.vehicules')->with('succes', 'Fiche véhicule mise à jour.');
    }

    public function statut(GestionGarde030Request $request, int $vehicule, VehiculesGarde033 $vehicules): RedirectResponse
    {
        $vehicules->changerStatut($request->user(), $vehicule, (string) $request->input('statut'));

        return redirect()->route('operations.garde.vehicules')->with('succes', 'État du véhicule enregistré.');
    }
}
