<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\AccesGroupe017;
use App\Services\GouvernanceGroupe017;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class GouvernanceGroupe017Controller extends Controller
{
    private const ROLES = ['direction', 'comptable', 'recouvrement', 'commercial', 'stock', 'lecteur', 'juridique', 'intervenant'];

    public function index(Request $request): View
    {
        abort_unless(AccesGroupe017::consulter($request->user()), 403);

        // Comptages strictement par societe_id ; aucune consolidation monétaire implicite.
        $societes = DB::table('societes')->orderBy('code')->get();
        $comptages = [];
        $tables = [
            'clients' => 'clients',
            'devis' => 'devis',
            'proformas' => 'proformas',
            'factures' => 'factures',
            'tickets_services' => 'tickets_services',
            'contrats_clients' => 'contrats_clients',
        ];
        foreach ($societes as $societe) {
            $id = (int) $societe->id;
            $comptages[$id] = [];
            foreach ($tables as $nom => $table) {
                $comptages[$id][$nom] = DB::table($table)->where('societe_id', $id)->count();
            }
            $comptages[$id]['habilitations'] = DB::table('user_societes')
                ->where('societe_id', $id)->count();
        }

        // Les comptes utilisateurs et les habilitations nominatives sont réservés à la direction groupe.
        $peutAdministrer = AccesGroupe017::administrer($request->user());
        $utilisateurs = $peutAdministrer
            ? DB::table('users')->where('actif', 1)->orderBy('nom')->limit(300)
                ->get(['id', 'nom', 'email'])
            : collect();
        $habilitations = $peutAdministrer
            ? DB::table('user_societes as us')
                ->join('users as u', 'u.id', '=', 'us.user_id')
                ->join('societes as s', 's.id', '=', 'us.societe_id')
                ->orderBy('s.code')->orderBy('u.nom')->orderBy('us.role')
                ->get(['us.user_id', 'us.societe_id', 'us.role', 'u.nom as utilisateur', 's.code as societe'])
            : collect();

        return view('groupe017.index', compact('societes', 'comptages', 'utilisateurs',
            'habilitations', 'peutAdministrer'));
    }

    public function creerSociete(Request $request, GouvernanceGroupe017 $service): RedirectResponse
    {
        abort_unless(AccesGroupe017::administrer($request->user()), 403);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/D',
                Rule::unique('societes', 'code')],
            'nom' => ['required', 'string', 'max:100'],
            'confirmation_inactive' => ['accepted'],
        ]);
        $service->creerSocieteInactive($request->user(), $data);
        return redirect()->route('groupe017.index')->with('succes',
            'Société créée inactive. Paramètres fiscaux et validation métier à confirmer avant activation.');
    }

    public function attribuer(Request $request, GouvernanceGroupe017 $service): RedirectResponse
    {
        abort_unless(AccesGroupe017::administrer($request->user()), 403);
        $data = $request->validate([
            'societe_id' => ['required', 'integer', Rule::exists('societes', 'id')],
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'role' => ['required', Rule::in(self::ROLES)],
        ]);
        $service->attribuerRoleLocal($request->user(), (int) $data['societe_id'],
            (int) $data['user_id'], $data['role']);
        return redirect()->route('groupe017.index')->with('succes', 'Habilitation locale attribuée et auditée.');
    }

    public function retirer(Request $request, GouvernanceGroupe017 $service): RedirectResponse
    {
        abort_unless(AccesGroupe017::administrer($request->user()), 403);
        $data = $request->validate([
            'societe_id' => ['required', 'integer', Rule::exists('societes', 'id')],
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'role' => ['required', Rule::in(self::ROLES)],
        ]);
        $service->retirerRoleLocal($request->user(), (int) $data['societe_id'],
            (int) $data['user_id'], $data['role']);
        return redirect()->route('groupe017.index')->with('succes', 'Habilitation locale révoquée et auditée.');
    }
}
