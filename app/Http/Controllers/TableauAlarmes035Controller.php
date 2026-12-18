<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Alarmes035;
use App\Services\IndicateursAlarmes035;
use App\Support\AccesAlarmes035;
use App\Support\CatalogueAlarmes035;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class TableauAlarmes035Controller extends Controller
{
    public function index(Request $request, IndicateursAlarmes035 $indicateurs, Alarmes035 $alarmes): View
    {
        abort_unless(AccesAlarmes035::voir($request->user()), 403);

        return view('alarmes035.tableau', ['t' => $indicateurs->lire(), 'file' => $alarmes->file()->limit(50)->get(), 'maintenant' => now(), 'types' => CatalogueAlarmes035::TYPES,
            'statuts' => CatalogueAlarmes035::STATUTS, 'peutTraiter' => AccesAlarmes035::traiter($request->user()), 'peutGerer' => AccesAlarmes035::gerer($request->user())]);
    }
}
