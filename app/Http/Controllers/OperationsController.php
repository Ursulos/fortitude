<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\SuiviOperations;
use App\Http\Requests\CreerInterventionServiceRequest;
use App\Http\Requests\CreerPlanMaintenanceRequest;
use App\Http\Requests\CreerTicketServiceRequest;
use App\Models\InterventionService;
use App\Models\PlanMaintenance;
use App\Models\TicketService;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class OperationsController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', TicketService::class);
        $societe = SocieteActive::id($request->user());
        $tickets = TicketService::query()->orderByDesc('date_demande')->orderByDesc('id')->paginate(20);
        $plans = PlanMaintenance::query()->where('actif', true)->orderBy('prochaine_visite')->limit(30)->get();
        $interventions = InterventionService::query()->where('statut', 'planifiee')
            ->orderBy('date_prevue')->limit(30)->get();
        $clients = DB::table('clients')->where('societe_id', $societe)->orderBy('nom')
            ->get(['id', 'code', 'nom']);
        $sites = DB::table('sites_clients')->where('societe_id', $societe)->orderBy('nom')
            ->get(['id', 'client_id', 'nom']);
        $contrats = DB::table('contrats_clients')->where('societe_id', $societe)->orderBy('reference')
            ->get(['id', 'client_id', 'reference']);
        $reclamations = DB::table('reclamations')->where('societe_id', $societe)->orderByDesc('id')
            ->limit(200)->get(['id', 'client_id', 'motif']);
        $noms = $clients->pluck('nom', 'id');
        return view('operations.index', compact('tickets', 'plans', 'interventions',
            'clients', 'sites', 'contrats', 'reclamations', 'noms'));
    }

    public function storeTicket(CreerTicketServiceRequest $request, SuiviOperations $action): RedirectResponse
    {
        $ticket = $action->creerTicket($request->validated());
        return redirect()->route('operations.tickets.show', $ticket)->with('succes', 'Ticket créé.');
    }

    public function showTicket(Request $request, TicketService $ticket): View
    {
        Gate::authorize('view', $ticket);
        $societe = SocieteActive::id($request->user());
        $client = DB::table('clients')->where('societe_id', $societe)
            ->where('id', $ticket->client_id)->first(['id', 'code', 'nom']);
        $site = $ticket->site_client_id === null ? null : DB::table('sites_clients')
            ->where('societe_id', $societe)->where('id', $ticket->site_client_id)->first(['nom', 'adresse']);
        $interventions = InterventionService::query()->where('ticket_id', $ticket->id)
            ->orderByDesc('date_prevue')->get();
        $techniciens = DB::table('users')->join('user_societes', 'users.id', '=', 'user_societes.user_id')
            ->where('user_societes.societe_id', $societe)->where('users.actif', 1)
            ->distinct()->orderBy('users.nom')->get(['users.id', 'users.nom']);
        return view('operations.ticket', compact('ticket', 'client', 'site', 'interventions', 'techniciens'));
    }

    public function statutTicket(Request $request, TicketService $ticket, SuiviOperations $action): RedirectResponse
    {
        Gate::authorize('update', $ticket);
        $donnees = $request->validate([
            'statut' => ['required', Rule::in(['en_cours', 'resolu', 'ferme'])],
        ]);
        $action->changerStatut($ticket, $donnees['statut']);
        return redirect()->route('operations.tickets.show', $ticket)->with('succes', 'Statut enregistré.');
    }

    public function storeIntervention(CreerInterventionServiceRequest $request, TicketService $ticket,
        SuiviOperations $action): RedirectResponse
    {
        $action->planifierIntervention($ticket, $request->validated());
        return redirect()->route('operations.tickets.show', $ticket)->with('succes', 'Intervention planifiée.');
    }

    public function terminerIntervention(Request $request, TicketService $ticket,
        InterventionService $intervention, SuiviOperations $action): RedirectResponse
    {
        Gate::authorize('update', $ticket);
        abort_unless((int) $intervention->ticket_id === (int) $ticket->id, 404);
        $donnees = $request->validate([
            'date_realisation' => ['required', 'date_format:Y-m-d\TH:i'],
            'compte_rendu' => ['required', 'string', 'max:5000'],
            'resultat' => ['required', Rule::in(['resolu', 'a_suivre'])],
        ]);
        $action->terminerIntervention($ticket, $intervention, $donnees);
        return redirect()->route('operations.tickets.show', $ticket)->with('succes', 'Compte rendu enregistré.');
    }

    public function storePlan(CreerPlanMaintenanceRequest $request, SuiviOperations $action): RedirectResponse
    {
        $action->creerPlan($request->validated());
        return redirect()->route('operations.index')->with('succes', 'Plan de maintenance enregistré.');
    }
}
