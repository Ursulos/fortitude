<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\RecouvrementDossier;
use App\Services\PilotageFinancier021C;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class PilotageFinancier021CController extends Controller
{
    public function __invoke(Request $request, PilotageFinancier021C $service): View
    {
        Gate::authorize('viewAny', RecouvrementDossier::class);
        $params = $request->validate([
            'annee'=>['nullable','integer','between:2001,2100'],
            'agence_id'=>['nullable','integer','min:1'],
        ]);
        $societe = SocieteActive::id($request->user());
        $annee = (int) ($params['annee'] ?? now()->year);
        $agence = isset($params['agence_id']) ? (int) $params['agence_id'] : null;
        $listeAgences = DB::table('agences')->where('societe_id',$societe)
            ->orderBy('nom')->get(['id','code','nom']);
        if ($agence !== null && ! $listeAgences->contains('id',$agence)) {
            abort(404);
        }
        $rapport = $service->lire($societe,$annee,$agence);
        return view('pilotage021c.index', compact('rapport','annee','agence','listeAgences'));
    }
}
