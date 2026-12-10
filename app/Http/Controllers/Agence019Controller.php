<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\GererAgence019;
use App\Http\Requests\EnregistrerAgence019Request;
use App\Support\AccesAgences019;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class Agence019Controller extends Controller
{
    public function index(Request $request): View
    {
        abort_unless(AccesAgences019::consulter($request->user()), 403);
        $societe = SocieteActive::id($request->user());
        $agences = DB::table('agences as a')
            ->leftJoin('clients as c', static function ($join): void {
                $join->on('c.agence_id', '=', 'a.id')->on('c.societe_id', '=', 'a.societe_id');
            })
            ->where('a.societe_id', $societe)
            ->select('a.id', 'a.code', 'a.nom', 'a.actif')
            ->selectRaw('COUNT(c.id) AS nombre_clients')
            ->groupBy('a.id', 'a.code', 'a.nom', 'a.actif')
            ->orderBy('a.code')->get();
        $peutAdministrer = AccesAgences019::administrer($request->user());
        return view('agences019.index', compact('agences', 'peutAdministrer'));
    }

    public function store(EnregistrerAgence019Request $request, GererAgence019 $gestion): RedirectResponse
    {
        $gestion->creer($request->user(), $request->validated());
        return redirect()->route('agences019.index')->with('succes', 'Agence créée.');
    }

    public function update(EnregistrerAgence019Request $request, int $agence,
        GererAgence019 $gestion): RedirectResponse
    {
        $gestion->modifier($request->user(), $agence, $request->validated());
        return redirect()->route('agences019.index')->with('succes', 'Agence mise à jour.');
    }
}
