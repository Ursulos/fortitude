<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\CreerMandatService024Request;
use App\Http\Requests\DefinirAppartenance024Request;
use App\Http\Requests\RevoquerMandatService024Request;
use App\Services\MandatsService024;
use App\Support\AccesMandats024;
use App\Support\CatalogueServices024;
use App\Support\ModulesSocietes022;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class MandatsService024Controller extends Controller
{
    public function index(Request $request, MandatsService024 $service): View
    {
        abort_unless(AccesMandats024::consulter($request->user()), 403);
        $installe = MandatsService024::installe();
        $peutEcrire = $installe && AccesMandats024::administrer($request->user());
        return view('mandats024.index', [
            'installe' => $installe,
            'peutEcrire' => $peutEcrire,
            'mandats' => $installe ? $service->liste() : [],
            'societes' => DB::table('societes')->where('actif', 1)->orderBy('nom')->get(['id', 'code', 'nom']),
            'services' => CatalogueServices024::SERVICES,
            'modules' => ModulesSocietes022::MODULES,
            'collaborateurs' => $peutEcrire ? $service->collaborateurs() : [],
            'derives' => $peutEcrire ? $service->derives() : [],
            'ecarts' => $peutEcrire ? $service->ecarts() : 0,
        ]);
    }

    public function store(CreerMandatService024Request $request, MandatsService024 $service): RedirectResponse
    {
        $d = $request->validated();
        $service->creer($request->user(), (int) $d['societe_prestataire_id'], (int) $d['societe_cliente_id'], (string) $d['service']);
        return redirect()->route('mandats024.index')->with('succes', 'Mandat de service enregistré, accès dérivés synchronisés.');
    }

    public function revoquer(RevoquerMandatService024Request $request, int $mandat, MandatsService024 $service): RedirectResponse
    {
        $service->revoquer($request->user(), $mandat, (string) $request->validated('motif'));
        return redirect()->route('mandats024.index')->with('succes', 'Mandat révoqué, accès dérivés retirés.');
    }

    public function appartenance(DefinirAppartenance024Request $request, int $utilisateur, MandatsService024 $service): RedirectResponse
    {
        $societe = $request->validated('societe_id');
        $service->definirAppartenance($request->user(), $utilisateur, $societe === null || $societe === '' ? null : (int) $societe);
        return redirect()->route('mandats024.index')->with('succes', 'Société d’appartenance enregistrée.');
    }

    public function synchroniser(Request $request, MandatsService024 $service): RedirectResponse
    {
        abort_unless(AccesMandats024::administrer($request->user()), 403);
        $r = $service->synchroniser($request->user());
        return redirect()->route('mandats024.index')
            ->with('succes', sprintf('Synchronisation terminée : %d accès ajouté(s), %d retiré(s).', $r['ajoutes'], $r['retires']));
    }
}
