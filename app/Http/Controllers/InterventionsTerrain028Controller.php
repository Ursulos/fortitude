<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ClotureIntervention028Request;
use App\Models\InterventionService;
use App\Models\TicketService;
use App\Services\InterventionsTerrain028;
use App\Services\ParcEquipements028;
use App\Support\AccesOperations;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class InterventionsTerrain028Controller extends Controller
{
    public function cloture(Request $request, TicketService $ticket, InterventionService $intervention): View|RedirectResponse
    {
        abort_unless(AccesOperations::ecrire($request->user()), 403);
        abort_unless((int) $intervention->ticket_id === (int) $ticket->id, 404);
        if ($intervention->statut !== 'planifiee' || $ticket->statut === 'ferme') {
            return redirect()->route('operations.tickets.show', $ticket->id)->withErrors(['intervention' => 'Cette intervention ne peut plus être clôturée.']);
        }
        $societe = SocieteActive::id($request->user());
        $peutMateriel = InterventionsTerrain028::peutSaisirMateriel($request->user(), $societe);
        return view('exploitation028.cloture', [
            'ticket' => $ticket, 'intervention' => $intervention, 'peutMateriel' => $peutMateriel,
            'equipements' => DB::table('equipements_028')->where('societe_id', $societe)->where('client_id', $ticket->client_id)->where('statut', '!=', 'retire')
                ->orderByRaw('site_client_id <=> ? DESC', [$ticket->site_client_id])->orderBy('designation')->limit(200)
                ->get(['id', 'designation', 'numero_serie', 'emplacement', 'statut', 'site_client_id']),
            'articles' => $peutMateriel ? DB::table('articles')->where('societe_id', $societe)->where('actif', 1)->orderBy('designation')->limit(1000)->get(['id', 'reference', 'designation', 'suivi_serie_021i']) : collect(),
            'constats' => ParcEquipements028::CONSTATS, 'typesMateriel' => InterventionsTerrain028::TYPES_MATERIEL,
        ]);
    }

    public function cloturer(ClotureIntervention028Request $request, TicketService $ticket, InterventionService $intervention, InterventionsTerrain028 $service): RedirectResponse
    {
        abort_unless((int) $intervention->ticket_id === (int) $ticket->id, 404);
        $service->cloturer($request->user(), (int) $ticket->id, (int) $intervention->id, $request->validated() + ['equipements' => (array) $request->input('equipements', []), 'materiel' => (array) $request->input('materiel', [])]);
        return redirect()->route('operations.tickets.show', $ticket->id)->with('succes', 'Intervention clôturée : compte rendu, équipements et matériel enregistrés.');
    }
}
