<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreerPieceComptable;
use App\Http\Requests\CreerAvoirRequest;
use App\Models\Avoir;
use App\Models\Client;
use App\Models\Facture;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class AvoirController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Avoir::class);
        $regles = [
            'du' => ['nullable', 'date_format:Y-m-d'],
            'au' => ['nullable', 'date_format:Y-m-d'],
        ];
        if ($request->filled('du')) {
            $regles['au'][] = 'after_or_equal:du';
        }
        $filtres = $request->validate($regles);
        $du = $filtres['du'] ?? '';
        $au = $filtres['au'] ?? '';
        $societe = SocieteActive::id($request->user());
        $base = DB::table('avoirs as a')
            ->leftJoin('clients as c', static function ($join): void {
                $join->on('c.id', '=', 'a.client_id')->on('c.societe_id', '=', 'a.societe_id');
            })
            ->where('a.societe_id', $societe)
            ->when($du !== '', static fn ($q) => $q->whereDate('a.date_avoir', '>=', $du))
            ->when($au !== '', static fn ($q) => $q->whereDate('a.date_avoir', '<=', $au));
        $avoirs = (clone $base)->select(['a.*', 'c.nom as client_nom'])
            ->orderByDesc('a.date_avoir')->orderByDesc('a.id')->paginate(20)->withQueryString();
        $synthese = (clone $base)->selectRaw('a.client_id, c.nom as client_nom, COUNT(*) as nombre, SUM(a.montant) as total, MAX(a.date_avoir) as dernier_avoir')
            ->groupBy('a.client_id', 'c.nom')->orderByDesc('total')->get();
        return view('avoirs.index', compact('avoirs', 'synthese', 'du', 'au'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Avoir::class);
        $clients = Client::query()->where('actif', 1)->orderBy('nom')->get(['id', 'code', 'nom']);
        $factures = Facture::query()->orderByDesc('date_facture')->limit(300)
            ->get(['numero', 'client_id', 'date_facture']);
        return view('avoirs.create', compact('clients', 'factures'));
    }

    public function store(CreerAvoirRequest $request, CreerPieceComptable $gestion): RedirectResponse
    {
        $gestion->avoir($request->validated());
        return redirect()->route('avoirs.index')->with('succes', 'Avoir enregistré.');
    }
}
