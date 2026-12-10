<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AnnulerRefacturationInterne023Request;
use App\Http\Requests\CreerRefacturationInterne023Request;
use App\Services\RefacturationInterne023;
use App\Support\AccesRefacturation023;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class RefacturationInterne023Controller extends Controller
{
    public function index(Request $request, RefacturationInterne023 $service): View
    {
        abort_unless(AccesRefacturation023::consulter($request->user()), 403);
        $request->validate(['annee' => ['nullable', 'integer', 'between:2000,2100']]);
        $annee = $request->integer('annee', (int) date('Y'));
        return view('refact023.index', [
            'annee' => $annee,
            'synthese' => $service->synthese($annee),
            'lignes' => $service->liste($annee),
            'societes' => DB::table('societes')->where('actif', 1)->orderBy('nom')->get(['id', 'code', 'nom']),
            'categories' => RefacturationInterne023::CATEGORIES,
            'peutEcrire' => AccesRefacturation023::administrer($request->user()),
        ]);
    }

    public function store(CreerRefacturationInterne023Request $request, RefacturationInterne023 $service): RedirectResponse
    {
        $donnees = $request->validated();
        $service->creer($request->user(), $donnees);
        return redirect()->route('refact023.index', ['annee' => substr($donnees['date_refacturation'], 0, 4)])
            ->with('succes', 'Refacturation interne enregistrée.');
    }

    public function annuler(AnnulerRefacturationInterne023Request $request, int $refacturation, RefacturationInterne023 $service): RedirectResponse
    {
        $service->annuler($request->user(), $refacturation, (string) $request->validated('motif'));
        return redirect()->route('refact023.index', ['annee' => $request->integer('annee', (int) date('Y'))])
            ->with('succes', 'Refacturation interne annulée.');
    }
}
