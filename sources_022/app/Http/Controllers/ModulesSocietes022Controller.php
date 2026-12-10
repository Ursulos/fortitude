<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ModifierModuleSociete022Request;
use App\Http\Requests\ModifierRestrictionRole022Request;
use App\Services\AdministrationModules022;
use App\Support\ModulesSocietes022;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class ModulesSocietes022Controller extends Controller
{
    public function index(Request $request): View
    {
        abort_unless((bool) $request->user()?->actif && $request->user()?->acces_groupe === 'complet', 403);
        $societes = DB::table('societes')->orderBy('nom')->get(['id','code','nom','actif']);
        $societe = $request->integer('societe');
        if ($societe < 1) {
            $societe = (int) ($societes->first()?->id ?? 0);
        }
        abort_unless($societes->contains('id', $societe), 404);
        $modules = DB::table('modules_societes_022')->where('societe_id', $societe)
            ->pluck('actif','module')->all();
        $restrictions = DB::table('restrictions_roles_modules_022')->where('societe_id', $societe)
            ->get(['module', 'role', 'restriction'])->keyBy(
                static fn(object $r): string => $r->module.'|'.$r->role
            );
        return view('modules022.index', [
            'societes' => $societes, 'societe' => $societe,
            'catalogue' => ModulesSocietes022::MODULES, 'roles' => ModulesSocietes022::ROLES,
            'modulesActifs' => $modules, 'restrictions' => $restrictions,
        ]);
    }

    public function changerModule(ModifierModuleSociete022Request $request, AdministrationModules022 $service): RedirectResponse
    {
        $data = $request->validated();
        $service->module($request->user(), (int) $data['societe_id'],
            $data['module'], (bool) $data['actif']);
        return redirect()->route('modules022.index', ['societe' => $data['societe_id']])
            ->with('succes', 'Activation du module mise à jour.');
    }

    public function changerRestriction(ModifierRestrictionRole022Request $request, AdministrationModules022 $service): RedirectResponse
    {
        $data = $request->validated();
        $service->restriction($request->user(), (int) $data['societe_id'],
            $data['module'], $data['role'], $data['restriction']);
        return redirect()->route('modules022.index', ['societe' => $data['societe_id']])
            ->with('succes', 'Restriction du rôle mise à jour.');
    }
}
