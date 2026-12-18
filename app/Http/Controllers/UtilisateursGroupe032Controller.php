<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\UtilisateursGroupe032;
use App\Support\AccesGroupe017;
use App\Support\CatalogueGroupe032;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class UtilisateursGroupe032Controller extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless(AccesGroupe017::administrer($request->user()), 403);

        $utilisateurs = DB::table('users as u')
            ->leftJoin('societes as s', 's.id', '=', 'u.societe_appartenance_id')
            ->leftJoin('user_mfa_credentials as m', 'm.user_id', '=', 'u.id')
            ->orderBy('u.nom')->limit(500)
            ->get(['u.id', 'u.nom', 'u.email', 'u.acces_groupe', 'u.actif', 'u.doit_changer_mot_de_passe',
                's.code as appartenance', 'm.confirmed_at as mfa_confirme']);
        $roles = DB::table('user_societes as us')
            ->join('societes as s', 's.id', '=', 'us.societe_id')
            ->whereNull('us.mandat_id')
            ->orderBy('s.code')->orderBy('us.role')
            ->get(['us.user_id', 's.code', 'us.role'])
            ->groupBy('user_id');
        $societes = DB::table('societes')->orderBy('code')->get(['id', 'code', 'nom', 'actif']);

        $reponse = response()->view('groupe032.utilisateurs', [
            'utilisateurs' => $utilisateurs, 'roles' => $roles, 'societes' => $societes,
            'rolesDisponibles' => CatalogueGroupe032::ROLES,
        ]);

        return $request->session()->has('mot_de_passe_temporaire') ? $reponse->header('Cache-Control', 'no-store') : $reponse;
    }

    public function store(Request $request, UtilisateursGroupe032 $service): RedirectResponse
    {
        abort_unless(AccesGroupe017::administrer($request->user()), 403);
        $data = $request->validate([
            'nom' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:150'],
            'societe_appartenance_id' => ['nullable', 'integer', Rule::exists('societes', 'id')],
            'societe_id' => ['nullable', 'integer', 'required_with:role', Rule::exists('societes', 'id')],
            'role' => ['nullable', 'required_with:societe_id', Rule::in(CatalogueGroupe032::ROLES)],
        ]);
        $acteur = $request->user();
        $cree = $service->creer($acteur, [
            'nom' => $data['nom'], 'email' => $data['email'],
            'societe_appartenance_id' => isset($data['societe_appartenance_id']) ? (int) $data['societe_appartenance_id'] : null,
            'acces_groupe' => 'aucun',
        ]);
        if (! empty($data['societe_id']) && ! empty($data['role'])) {
            $service->attribuerRole($acteur, $cree['id'], (int) $data['societe_id'], $data['role']);
        }

        return redirect()->route('groupe032.utilisateurs')
            ->with('succes', 'Compte créé. Remettez le mot de passe temporaire ci-dessous à la personne : il ne sera plus affiché.')
            ->with('mot_de_passe_temporaire', ['email' => mb_strtolower(trim($data['email'])), 'mot_de_passe' => $cree['mot_de_passe']])
            ->header('Cache-Control', 'no-store');
    }

    public function etat(Request $request, int $utilisateur, UtilisateursGroupe032 $service): RedirectResponse
    {
        abort_unless(AccesGroupe017::administrer($request->user()), 403);
        $data = $request->validate(['actif' => ['required', 'boolean']]);
        $service->changerEtat($request->user(), $utilisateur, (bool) $data['actif']);

        return redirect()->route('groupe032.utilisateurs')
            ->with('succes', $data['actif'] ? 'Compte réactivé.' : 'Compte désactivé : plus aucune connexion possible.');
    }

    public function reinitialiser(Request $request, int $utilisateur, UtilisateursGroupe032 $service): RedirectResponse
    {
        abort_unless(AccesGroupe017::administrer($request->user()), 403);
        $motDePasse = $service->reinitialiser($request->user(), $utilisateur);
        $email = (string) DB::table('users')->where('id', $utilisateur)->value('email');

        return redirect()->route('groupe032.utilisateurs')
            ->with('succes', 'Mot de passe réinitialisé. Remettez le mot de passe temporaire ci-dessous : il ne sera plus affiché.')
            ->with('mot_de_passe_temporaire', ['email' => $email, 'mot_de_passe' => $motDePasse])
            ->header('Cache-Control', 'no-store');
    }
}
