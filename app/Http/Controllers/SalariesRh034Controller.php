<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GestionRh034Request;
use App\Models\Agent030;
use App\Models\Salarie034;
use App\Services\SalariesRh034;
use App\Support\AccesRh034;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class SalariesRh034Controller extends Controller
{
    private const CHAMPS = ['matricule', 'nom', 'prenom', 'fonction', 'type_contrat', 'date_entree', 'date_fin_contrat', 'telephone', 'email', 'user_id', 'agent_id',
        'conges_annuels_jours', 'observations'];

    public function index(Request $request, SalariesRh034 $salaries): View
    {
        abort_unless(AccesRh034::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(SalariesRh034::STATUTS))], 'type_contrat' => ['nullable', Rule::in(array_keys(SalariesRh034::TYPES_CONTRAT))],
            'q' => ['nullable', 'string', 'max:60']]);

        return view('rh034.salaries', ['salaries' => $salaries->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f, 'statuts' => SalariesRh034::STATUTS,
            'types' => SalariesRh034::TYPES_CONTRAT, 'peutGerer' => AccesRh034::gerer($request->user()), 'aujourdhui' => now()->toDateString(),
            'proche' => now()->addDays(SalariesRh034::ECHEANCE_PROCHE_JOURS)->toDateString()]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesRh034::gerer($request->user()), 403);

        return view('rh034.salarie_formulaire', ['salarie' => null, 'valeurs' => ['date_entree' => now()->toDateString(), 'type_contrat' => 'cdi', 'conges_annuels_jours' => SalariesRh034::CONGES_ANNUELS_DEFAUT],
            'types' => SalariesRh034::TYPES_CONTRAT, 'utilisateurs' => $this->utilisateurs($request), 'agents' => $this->agents()]);
    }

    public function store(GestionRh034Request $request, SalariesRh034 $salaries): RedirectResponse
    {
        $s = $salaries->creer($request->user(), $request->only(self::CHAMPS));

        return redirect()->route('rh.salaries')->with('succes', 'Dossier de '.$s->prenom.' '.$s->nom.' enregistré.');
    }

    public function edit(Request $request, int $salarie): View
    {
        abort_unless(AccesRh034::gerer($request->user()), 403);
        $s = Salarie034::query()->findOrFail($salarie);

        return view('rh034.salarie_formulaire', ['salarie' => $s, 'valeurs' => $s->getAttributes(), 'types' => SalariesRh034::TYPES_CONTRAT,
            'utilisateurs' => $this->utilisateurs($request), 'agents' => $this->agents()]);
    }

    public function update(GestionRh034Request $request, int $salarie, SalariesRh034 $salaries): RedirectResponse
    {
        $salaries->modifier($request->user(), $salarie, $request->only(self::CHAMPS));

        return redirect()->route('rh.salaries')->with('succes', 'Dossier mis à jour.');
    }

    public function statut(GestionRh034Request $request, int $salarie, SalariesRh034 $salaries): RedirectResponse
    {
        $salaries->changerStatut($request->user(), $salarie, (string) $request->input('statut'), $request->input('date_sortie'));

        return redirect()->route('rh.salaries')->with('succes', 'Statut du salarié enregistré.');
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function utilisateurs(Request $request)
    {
        return DB::table('user_societes as us')->join('users as u', 'u.id', '=', 'us.user_id')->where('us.societe_id', SocieteActive::id($request->user()))
            ->whereNull('us.mandat_id')->where('u.actif', 1)->distinct()->orderBy('u.nom')->get(['u.id', 'u.nom']);
    }

    /** @return \Illuminate\Support\Collection<int, Agent030> */
    private function agents()
    {
        return Agent030::query()->where('statut', '!=', 'sorti')->orderBy('nom')->get(['id', 'nom', 'prenom', 'matricule']);
    }
}
