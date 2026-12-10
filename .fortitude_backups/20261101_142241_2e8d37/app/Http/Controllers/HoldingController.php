<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ConsulterHoldingRequest;
use App\Services\ConsolidationHolding;
use Illuminate\Contracts\View\View;

final class HoldingController extends Controller
{
    public function __invoke(ConsulterHoldingRequest $request, ConsolidationHolding $service): View
    {
        $annee = (int) $request->validated('annee');
        $rapport = $service->calculer($request->user(), $annee);

        return view('holding.index', compact('rapport', 'annee'));
    }
}
