<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreerPieceComptable;
use App\Http\Requests\CreerEncaissementRequest;
use App\Models\Encaissement;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class EncaissementController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Encaissement::class);
        $filtres = $request->validate([
            'annee' => ['nullable', 'integer', 'between:2000,2100'],
            'statut' => ['nullable', 'in:recu_non_depose,depose,credite,rejete'],
        ]);
        $annee = (int) ($filtres['annee'] ?? date('Y'));
        $statut = (string) ($filtres['statut'] ?? '');
        $encaissements = Encaissement::query()
            ->whereYear('date_encaissement', $annee)
            ->when($statut !== '', static fn ($q) => $q->where('statut', $statut))
            ->orderByDesc('date_encaissement')->orderByDesc('id')
            ->paginate(20)->withQueryString();
        return view('encaissements.index', compact('encaissements', 'annee', 'statut'));
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Encaissement::class);
        $societe = SocieteActive::id($request->user());
        $comptes = DB::table('comptes')->where('societe_id', $societe)->where('actif', 1)
            ->orderBy('libelle')->get(['id', 'libelle']);
        $numeroPropose = $request->query('numero', '');
        $numeroPropose = is_string($numeroPropose) ? mb_substr($numeroPropose, 0, 50) : '';
        return view('encaissements.create', compact('comptes', 'numeroPropose'));
    }

    public function store(CreerEncaissementRequest $request, CreerPieceComptable $gestion): RedirectResponse
    {
        $gestion->encaissement($request->validated());
        return redirect()->route('encaissements.index')->with('succes', 'Encaissement enregistré.');
    }

    public function aCreer(Request $request): View
    {
        Gate::authorize('viewAny', Encaissement::class);
        $societe = SocieteActive::id($request->user());
        $lignes = DB::table('encaissements as e')
            ->where('e.societe_id', $societe)
            ->whereNotNull('e.numero_facture')->where('e.numero_facture', '<>', '')
            ->where('e.statut', '<>', 'rejete')
            ->whereNotExists(static function ($sous): void {
                $sous->selectRaw('1')->from('factures as f')
                    ->whereColumn('f.societe_id', 'e.societe_id')
                    ->whereColumn('f.numero', 'e.numero_facture');
            })
            ->selectRaw('e.numero_facture, COUNT(*) as nombre, MIN(e.date_encaissement) as premiere_date, SUM(e.montant) as montant')
            ->groupBy('e.numero_facture')->orderBy('premiere_date')->paginate(20);
        return view('encaissements.a-creer', compact('lignes'));
    }
}
