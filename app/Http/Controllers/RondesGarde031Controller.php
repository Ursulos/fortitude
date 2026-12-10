<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GestionGarde030Request;
use App\Http\Requests\PlanificationGarde030Request;
use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Models\Ronde031;
use App\Models\Vacation030;
use App\Services\RondesGarde031;
use App\Support\AccesGardiennage030;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class RondesGarde031Controller extends Controller
{
    private const CHAMPS = ['poste_id', 'nom', 'consignes', 'frequence_min', 'points'];

    public function index(Request $request, RondesGarde031 $rondes): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['poste_id' => ['nullable', 'integer'], 'actif' => ['nullable', 'in:0,1'], 'mois' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        $mois = $f['mois'] ?? now()->format('Y-m');
        return view('gardiennage031.rondes', ['rondes' => $rondes->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f, 'mois' => $mois,
            'taux' => $rondes->tauxRealisation($mois, isset($f['poste_id']) ? (int) $f['poste_id'] : null), 'postes' => PosteGarde030::query()->orderBy('nom')->get(['id', 'nom']),
            'peutGerer' => AccesGardiennage030::gerer($request->user()), 'peutPlanifier' => AccesGardiennage030::planifier($request->user())]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        return view('gardiennage031.ronde_formulaire', ['ronde' => null, 'valeurs' => ['frequence_min' => 120], 'postes' => PosteGarde030::query()->where('actif', 1)->orderBy('nom')->get(['id', 'nom'])]);
    }

    public function store(GestionGarde030Request $request, RondesGarde031 $rondes): RedirectResponse
    {
        $r = $rondes->creer($request->user(), $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.rondes')->with('succes', 'Ronde « '.$r->nom.' » enregistrée.');
    }

    public function edit(Request $request, int $ronde, RondesGarde031 $rondes): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        $r = Ronde031::query()->findOrFail($ronde);
        return view('gardiennage031.ronde_formulaire', ['ronde' => $r, 'valeurs' => $r->getAttributes() + ['points' => $rondes->pointsTexte($ronde)],
            'postes' => PosteGarde030::query()->orderBy('nom')->get(['id', 'nom'])]);
    }

    public function update(GestionGarde030Request $request, int $ronde, RondesGarde031 $rondes): RedirectResponse
    {
        $rondes->modifier($request->user(), $ronde, $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.rondes')->with('succes', 'Ronde mise à jour.');
    }

    public function basculer(GestionGarde030Request $request, int $ronde, RondesGarde031 $rondes): RedirectResponse
    {
        $rondes->basculer($request->user(), $ronde, $request->boolean('actif'));
        return redirect()->route('operations.garde.rondes')->with('succes', $request->boolean('actif') ? 'Ronde réactivée.' : 'Ronde désactivée.');
    }

    public function saisie(Request $request, int $ronde, RondesGarde031 $rondes): View
    {
        abort_unless(AccesGardiennage030::planifier($request->user()), 403);
        $r = Ronde031::query()->findOrFail($ronde);
        $vacations = Vacation030::query()->leftJoin('agents_030 as a', 'a.id', '=', 'vacations_030.agent_id')->where('vacations_030.poste_id', $r->poste_id)
            ->whereIn('vacations_030.statut', ['en_cours', 'terminee'])->whereNotNull('vacations_030.arrivee_le')
            ->where('vacations_030.debut', '>=', now()->subDays(RondesGarde031::ANCIENNETE_MAX_JOURS)->format('Y-m-d H:i:s'))->orderByDesc('vacations_030.debut')->limit(60)
            ->get(['vacations_030.id', 'vacations_030.debut', 'vacations_030.fin', 'vacations_030.arrivee_le', 'vacations_030.depart_le', 'a.nom as agent_nom', 'a.prenom as agent_prenom']);
        return view('gardiennage031.ronde_saisie', ['ronde' => $r, 'points' => $rondes->points($ronde), 'vacations' => $vacations, 'resultats' => RondesGarde031::RESULTATS,
            'agents' => Agent030::query()->where('statut', 'actif')->orderBy('nom')->get(['id', 'nom', 'prenom']), 'maintenant' => now()->format('Y-m-d\TH:i'),
            'avant' => now()->subMinutes(30)->format('Y-m-d\TH:i')]);
    }

    public function executer(PlanificationGarde030Request $request, int $ronde, RondesGarde031 $rondes): RedirectResponse
    {
        $e = $rondes->saisir($request->user(), $ronde, $request->all());
        return redirect()->route('operations.garde.executions.show', $e->id)->with('succes', $e->statut === 'complete' ? 'Ronde enregistrée : tous les points ont été contrôlés.' : 'Ronde enregistrée comme incomplète : '.$e->nb_non_visites.' point(s) non visité(s).');
    }

    public function historique(Request $request, RondesGarde031 $rondes): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['poste_id' => ['nullable', 'integer'], 'ronde_id' => ['nullable', 'integer'], 'statut' => ['nullable', Rule::in(['complete', 'incomplete'])],
            'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d'], 'anomalies' => ['nullable', 'in:1']]);
        return view('gardiennage031.executions', ['executions' => $rondes->executions($f)->paginate(30)->withQueryString(), 'filtres' => $f,
            'postes' => PosteGarde030::query()->orderBy('nom')->get(['id', 'nom']), 'rondes' => Ronde031::query()->orderBy('nom')->get(['id', 'nom'])]);
    }

    public function execution(Request $request, int $execution, RondesGarde031 $rondes): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        return view('gardiennage031.execution', $rondes->detail($execution) + ['resultats' => RondesGarde031::RESULTATS, 'peutPlanifier' => AccesGardiennage030::planifier($request->user())]);
    }
}
