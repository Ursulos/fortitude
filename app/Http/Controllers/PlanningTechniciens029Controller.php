<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\DeplacerIntervention029Request;
use App\Models\InterventionService;
use App\Services\PlanningTechniciens029;
use App\Support\AccesOperations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PlanningTechniciens029Controller extends Controller
{
    public function index(Request $request, PlanningTechniciens029 $planning): View
    {
        abort_unless(AccesOperations::voir($request->user()), 403);
        $f = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'technicien_id' => ['nullable', 'integer']]);
        $date = $f['date'] ?? now()->toDateString();
        return view('exploitation029.planning', [
            'planning' => $planning->semaine($date, isset($f['technicien_id']) ? (int) $f['technicien_id'] : null),
            'techniciens' => $planning->techniciens(), 'technicienId' => $f['technicien_id'] ?? null,
            'peutEcrire' => AccesOperations::ecrire($request->user()), 'aujourdhui' => now()->toDateString(),
        ]);
    }

    public function deplacer(DeplacerIntervention029Request $request, InterventionService $intervention, PlanningTechniciens029 $planning): RedirectResponse
    {
        $v = $request->validated();
        $planning->deplacer($request->user(), (int) $intervention->id, $v);
        return redirect()->route('operations.planning.index', array_filter(['date' => $v['date'] ?? substr((string) $intervention->date_prevue, 0, 10)]))
            ->with('succes', 'Intervention replanifiée.');
    }
}
