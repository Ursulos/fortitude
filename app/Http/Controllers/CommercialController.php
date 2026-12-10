<?php
declare(strict_types=1);
namespace App\Http\Controllers;
use App\Actions\SuiviCommercial;
use App\Http\Requests\ActiviteCommercialeRequest;
use App\Http\Requests\OpportuniteCommercialeRequest;
use App\Http\Requests\ProspectCommercialRequest;
use App\Models\ActiviteCommerciale;
use App\Models\Opportunite;
use App\Models\Prospect;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class CommercialController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Prospect::class);
        $societe = SocieteActive::id($request->user());
        $prospects = Prospect::query()->orderByDesc('id')->paginate(20, ['*'], 'prospects_page');
        $pipeline = Opportunite::query()->orderBy('cloture_prevue')->orderByDesc('id')->get();
        // Les devis/proformas V2 sont seulement lus ; leur statut est autoritaire.
        $devis = DB::table('devis')->where('societe_id', $societe)
            ->orderByDesc('date_devis')->limit(30)->get();
        $proformas = DB::table('proformas')->where('societe_id', $societe)
            ->orderByDesc('date_validation')->limit(30)->get();
        $devisParEtat = DB::table('devis')->where('societe_id', $societe)
            ->select('etat')->selectRaw('COUNT(*) AS nombre')->groupBy('etat')->pluck('nombre', 'etat');
        $proformasValidees = DB::table('proformas')->where('societe_id', $societe)->count();
        return view('commercial.index', compact('prospects', 'pipeline', 'devis', 'proformas', 'devisParEtat', 'proformasValidees'));
    }

    public function storeProspect(ProspectCommercialRequest $request, SuiviCommercial $suivi): RedirectResponse
    {
        $prospect = $suivi->prospect($request->validated());
        return redirect()->route('commercial.prospects.show', $prospect)->with('succes', 'Prospect enregistré.');
    }
    public function showProspect(Prospect $prospect): View
    {
        Gate::authorize('view', $prospect);
        $opportunites = Opportunite::query()->where('prospect_id', $prospect->id)->orderByDesc('id')->get();
        return view('commercial.prospect', compact('prospect', 'opportunites'));
    }
    public function updateProspect(ProspectCommercialRequest $request, Prospect $prospect, SuiviCommercial $suivi): RedirectResponse
    {
        $suivi->prospect($request->validated(), $prospect);
        return redirect()->route('commercial.prospects.show', $prospect)->with('succes', 'Prospect mis à jour.');
    }
    public function storeOpportunite(OpportuniteCommercialeRequest $request, Prospect $prospect, SuiviCommercial $suivi): RedirectResponse
    {
        $opportunite = $suivi->opportunite($prospect, $request->validated());
        return redirect()->route('commercial.opportunites.show', $opportunite)->with('succes', 'Opportunité enregistrée.');
    }
    public function showOpportunite(Request $request, Opportunite $opportunite): View
    {
        Gate::authorize('view', $opportunite);
        $prospect = Prospect::query()->findOrFail($opportunite->prospect_id);
        $societe = SocieteActive::id($request->user());
        $activites = ActiviteCommerciale::query()->where('opportunite_id', $opportunite->id)
            ->orderByDesc('date_activite')->limit(50)->get();
        $devis = DB::table('devis')->where('societe_id', $societe)->orderByDesc('date_devis')->limit(100)->get();
        $proformas = DB::table('proformas')->where('societe_id', $societe)->orderByDesc('date_validation')->limit(100)->get();
        return view('commercial.opportunite', compact('opportunite', 'prospect', 'activites', 'devis', 'proformas'));
    }
    public function updateOpportunite(OpportuniteCommercialeRequest $request, Opportunite $opportunite, SuiviCommercial $suivi): RedirectResponse
    {
        $prospect = Prospect::query()->findOrFail($opportunite->prospect_id);
        $suivi->opportunite($prospect, $request->validated(), $opportunite);
        return redirect()->route('commercial.opportunites.show', $opportunite)->with('succes', 'Opportunité mise à jour.');
    }
    public function storeActivite(ActiviteCommercialeRequest $request, Opportunite $opportunite, SuiviCommercial $suivi): RedirectResponse
    {
        $suivi->activite($opportunite, $request->validated());
        return redirect()->route('commercial.opportunites.show', $opportunite)->with('succes', 'Activité enregistrée.');
    }
}
