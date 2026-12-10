<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GenererVisiteMaintenance028Request;
use App\Http\Requests\ModifierPlanMaintenance028Request;
use App\Models\PlanMaintenance;
use App\Services\MaintenancePreventive028;
use App\Support\AccesOperations;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class MaintenancePreventive028Controller extends Controller
{
    public function index(Request $request, MaintenancePreventive028 $service): View
    {
        abort_unless(AccesOperations::voir($request->user()), 403);
        return view('exploitation028.preventif', [
            'plans' => $service->plans()->limit(300)->get(), 'aPlanifier' => $service->aPlanifier()->get(), 'visites' => $service->visites(50),
            'techniciens' => $this->techniciens($request), 'peutEcrire' => AccesOperations::ecrire($request->user()),
            'demain' => now()->addDay()->format('Y-m-d').'T09:00',
        ]);
    }

    public function edit(Request $request, int $plan): View
    {
        abort_unless(AccesOperations::ecrire($request->user()), 403);
        return view('exploitation028.plan_formulaire', ['plan' => PlanMaintenance::query()->findOrFail($plan),
            'techniciens' => $this->techniciens($request), 'periodicites' => array_keys(MaintenancePreventive028::PAS_MOIS)]);
    }

    public function update(ModifierPlanMaintenance028Request $request, int $plan, MaintenancePreventive028 $service): RedirectResponse
    {
        $service->modifierPlan($request->user(), $plan, $request->validated());
        return redirect()->route('operations.preventif.index')->with('succes', 'Plan de maintenance mis à jour.');
    }

    public function suspendre(Request $request, int $plan, MaintenancePreventive028 $service): RedirectResponse
    {
        $service->basculer($request->user(), $plan, false);
        return redirect()->route('operations.preventif.index')->with('succes', 'Plan suspendu : plus aucune visite ne sera proposée.');
    }

    public function reprendre(Request $request, int $plan, MaintenancePreventive028 $service): RedirectResponse
    {
        $service->basculer($request->user(), $plan, true);
        return redirect()->route('operations.preventif.index')->with('succes', 'Plan repris.');
    }

    public function generer(GenererVisiteMaintenance028Request $request, int $plan, MaintenancePreventive028 $service): RedirectResponse
    {
        $ticket = $service->generer($request->user(), $plan, $request->validated());
        return redirect()->route('operations.tickets.show', $ticket->id)->with('succes', 'Visite générée : ticket '.$ticket->reference.' et intervention planifiée.');
    }

    public function genererTout(Request $request, MaintenancePreventive028 $service): RedirectResponse
    {
        $r = $service->genererToutes($request->user());
        $retour = redirect()->route('operations.preventif.index')->with('succes', $r['generees'].' visite(s) générée(s) (le lendemain à 9 h, technicien par défaut du plan).');
        return $r['echecs'] === [] ? $retour : $retour->withErrors(['plans' => implode(' — ', $r['echecs'])]);
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function techniciens(Request $request)
    {
        return DB::table('user_societes as us')->join('users as u', 'u.id', '=', 'us.user_id')->where('us.societe_id', SocieteActive::id($request->user()))
            ->where('u.actif', 1)->distinct()->orderBy('u.nom')->get(['u.id', 'u.nom']);
    }
}
