<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ConsulterStatistiquesPeriodeRequest;
use App\Services\StatistiquesPeriode;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;

final class StatistiquesPeriodeController extends Controller
{
    public function __invoke(ConsulterStatistiquesPeriodeRequest $request, StatistiquesPeriode $service): View
    {
        $donnees = $request->validated();
        $societeId = SocieteActive::id($request->user());
        $rapport = $service->calculer($societeId, (string) $donnees['du'], (string) $donnees['au']);

        return view('statistiques.periode', compact('rapport'));
    }
}
