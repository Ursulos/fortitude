<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\IndicateursRh034;
use App\Services\SalariesRh034;
use App\Support\AccesRh034;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class TableauRh034Controller extends Controller
{
    public function index(Request $request, IndicateursRh034 $indicateurs, SalariesRh034 $salaries): View
    {
        abort_unless(AccesRh034::voir($request->user()), 403);

        return view('rh034.tableau', ['t' => $indicateurs->lire(), 'echeances' => $salaries->echeances()->limit(15)->get(), 'aujourdhui' => now()->toDateString(),
            'types' => SalariesRh034::TYPES_CONTRAT, 'peutGerer' => AccesRh034::gerer($request->user())]);
    }
}
