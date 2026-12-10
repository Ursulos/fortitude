<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\GestionTresorerie;
use App\Http\Requests\CreerPrevisionTresorerieRequest;
use App\Models\PrevisionTresorerie;
use App\Support\SocieteActive;
use App\Support\TableauTresorerie;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

final class TresorerieController extends Controller
{
    public function index(Request $request, TableauTresorerie $tableau): View
    {
        Gate::authorize('viewAny', PrevisionTresorerie::class);
        $societe = SocieteActive::id($request->user());
        $horizons = $tableau->horizons($societe);
        $constat = $tableau->constat($societe);
        $previsions = PrevisionTresorerie::query()
            ->orderBy('date_prevue')->orderBy('id')->paginate(20);
        return view('tresorerie.index', compact('horizons', 'constat', 'previsions'));
    }

    public function store(CreerPrevisionTresorerieRequest $request, GestionTresorerie $gestion): RedirectResponse
    {
        $gestion->creer($request->validated());
        return redirect()->route('tresorerie.index')->with('succes', 'Prévision enregistrée.');
    }

    public function annuler(PrevisionTresorerie $prevision, GestionTresorerie $gestion): RedirectResponse
    {
        Gate::authorize('update', $prevision);
        $gestion->annuler($prevision);
        return redirect()->route('tresorerie.index')->with('succes', 'Prévision annulée.');
    }
}
