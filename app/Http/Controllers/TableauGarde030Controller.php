<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\AgentsGarde030;
use App\Services\IndicateursSentinel031;
use App\Services\RapportGarde030;
use App\Support\AccesGardiennage030;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

final class TableauGarde030Controller extends Controller
{
    public function index(Request $request, IndicateursSentinel031 $indicateurs, AgentsGarde030 $agents): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        return view('gardiennage030.tableau', ['t' => $indicateurs->lire(), 'habilitations' => $agents->habilitationsProches()->limit(15)->get(), 'aujourdhui' => now()->toDateString(),
            'peutGerer' => AccesGardiennage030::gerer($request->user()), 'peutPlanifier' => AccesGardiennage030::planifier($request->user())]);
    }

    public function rapport(Request $request, RapportGarde030 $rapport): View|Response
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['mois' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'poste_id' => ['nullable', 'integer'], 'format' => ['nullable', 'in:csv']]);
        $r = $rapport->heures($f['mois'] ?? now()->format('Y-m'), isset($f['poste_id']) ? (int) $f['poste_id'] : null);
        if (($f['format'] ?? null) === 'csv') {
            return response($rapport->csv($r), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="heures-gardiennage-'.$r['mois'].'.csv"']);
        }
        return view('gardiennage030.rapport', ['r' => $r, 'filtres' => $f, 'postes' => \App\Models\PosteGarde030::query()->orderBy('nom')->get(['id', 'nom'])]);
    }
}
