<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\DecisionRh034Request;
use App\Http\Requests\GestionRh034Request;
use App\Models\Salarie034;
use App\Services\CongesRh034;
use App\Support\AccesRh034;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class CongesRh034Controller extends Controller
{
    public function index(Request $request, CongesRh034 $conges): View
    {
        abort_unless(AccesRh034::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(CongesRh034::STATUTS))], 'type' => ['nullable', Rule::in(array_keys(CongesRh034::TYPES))],
            'salarie_id' => ['nullable', 'integer'], 'annee' => ['nullable', 'integer', 'between:2000,2100']]);
        $annee = (int) ($f['annee'] ?? now()->year);
        $salaries = Salarie034::query()->where('statut', 'actif')->orderBy('nom')->orderBy('prenom')->get();
        $soldes = [];
        foreach ($salaries as $s) {
            $soldes[$s->id] = $conges->solde($s, $annee);
        }

        return view('rh034.conges', ['conges' => $conges->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f, 'salaries' => $salaries, 'soldes' => $soldes, 'annee' => $annee,
            'types' => CongesRh034::TYPES, 'statuts' => CongesRh034::STATUTS, 'peutGerer' => AccesRh034::gerer($request->user()), 'peutDecider' => AccesRh034::decider($request->user()),
            'aujourdhui' => now()->toDateString()]);
    }

    public function store(GestionRh034Request $request, CongesRh034 $conges): RedirectResponse
    {
        $c = $conges->demander($request->user(), $request->only(['salarie_id', 'type', 'debut', 'fin', 'jours', 'motif']));

        return redirect()->route('rh.conges')->with('succes', 'Demande n° '.$c->id.' enregistrée ('.rtrim(rtrim(number_format((float) $c->jours, 1, ',', ''), '0'), ',').' jour(s) ouvrable(s)).');
    }

    public function decision(DecisionRh034Request $request, int $conge, CongesRh034 $conges): RedirectResponse
    {
        $c = $conges->decider($request->user(), $conge, (string) $request->input('decision'), $request->input('motif_decision'));

        return redirect()->route('rh.conges')->with('succes', $c->statut === 'approuve' ? 'Congé approuvé.' : 'Demande refusée.');
    }

    public function annuler(GestionRh034Request $request, int $conge, CongesRh034 $conges): RedirectResponse
    {
        $conges->annuler($request->user(), $conge, $request->input('motif_annulation'));

        return redirect()->route('rh.conges')->with('succes', 'Congé annulé.');
    }
}
