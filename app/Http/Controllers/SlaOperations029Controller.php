<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ConfigurerSla029Request;
use App\Services\SlaOperations029;
use App\Support\AccesOperations;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class SlaOperations029Controller extends Controller
{
    public function edit(Request $request, SlaOperations029 $sla): View
    {
        abort_unless(AccesOperations::voir($request->user()), 403);
        return view('exploitation029.sla', ['cibles' => $sla->cibles(SocieteActive::id($request->user())), 'priorites' => SlaOperations029::PRIORITES,
            'defauts' => SlaOperations029::DEFAUTS, 'peutConfigurer' => SlaOperations029::peutConfigurer($request->user())]);
    }

    public function update(ConfigurerSla029Request $request, SlaOperations029 $sla): RedirectResponse
    {
        $sla->enregistrer($request->user(), (array) $request->validated('sla'));
        return redirect()->route('operations.sla.edit')->with('succes', 'Délais d’intervention enregistrés.');
    }
}
