<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ConsulterHoldingRequest;
use App\Services\ConsolidationHolding;
use App\Support\SeriesHolding020JB;
use Illuminate\Contracts\View\View;

final class HoldingController extends Controller
{
    public function __invoke(ConsulterHoldingRequest $request, ConsolidationHolding $service): View
    {
        $annee = (int) $request->validated('annee');
        $rapport = $service->calculer($request->user(), $annee);

        // Les variables doivent être remises à Blade explicitement :
        // l'initialisation dans le template 020-J provoquait une erreur 500.
        $series = SeriesHolding020JB::depuisRapport($rapport, $annee);

        return view('holding.index', array_merge(compact('rapport', 'annee'), $series));
    }
}
