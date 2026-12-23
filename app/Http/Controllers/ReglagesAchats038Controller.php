<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\DemandeursAchat038;
use App\Services\ParametresAchats038;
use App\Support\AccesAchats038;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Réglages des achats par la direction : seuil d'approbation automatique, durée de validité, comptes demandeurs. */
final class ReglagesAchats038Controller extends Controller
{
    public function index(Request $request, ParametresAchats038 $parametres, DemandeursAchat038 $demandeurs): View
    {
        $user = $request->user();
        abort_unless(AccesAchats038::gerer($user), 403);
        $societe = SocieteActive::id($user);

        return view('achats038.reglages', ['parametres' => $parametres->lire($societe), 'demandeurs' => $demandeurs->liste($user), 'eligibles' => $demandeurs->eligibles($user),
            'agences' => DB::table('agences')->where('societe_id', $societe)->where('actif', 1)->orderBy('nom')->get(['id', 'code', 'nom'])]);
    }

    public function parametres(Request $request, ParametresAchats038 $parametres): RedirectResponse
    {
        $parametres->enregistrer($request->user(), $request->input('seuil_approbation_auto'), $request->input('validite_jours'));

        return redirect()->route('achats.reglages')->with('succes', 'Réglages enregistrés.');
    }

    public function ajouter(Request $request, DemandeursAchat038 $demandeurs): RedirectResponse
    {
        $agence = trim((string) $request->input('agence_id'));
        $demandeurs->ajouter($request->user(), (int) $request->input('user_id'), $agence === '' ? null : (int) $agence);

        return redirect()->route('achats.reglages')->with('succes', 'Demandeur ajouté : son compte ne donne accès qu’aux demandes d’achat.');
    }

    public function changer(Request $request, int $demandeur, DemandeursAchat038 $demandeurs): RedirectResponse
    {
        $agence = trim((string) $request->input('agence_id'));
        $demandeurs->changer($request->user(), $demandeur, (bool) $request->input('actif'), $agence === '' ? null : (int) $agence);

        return redirect()->route('achats.reglages')->with('succes', 'Demandeur mis à jour.');
    }
}
