<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\UtilisateursGroupe032;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class MotDePasse032Controller extends Controller
{
    public function form(Request $request): View
    {
        return view('compte032.mot-de-passe', ['obligatoire' => (bool) $request->user()->getAttribute('doit_changer_mot_de_passe')]);
    }

    public function maj(Request $request, UtilisateursGroupe032 $service): RedirectResponse
    {
        $data = $request->validate([
            'mot_de_passe_actuel' => ['required', 'string'],
            'mot_de_passe' => ['required', 'string', 'max:200', 'confirmed'],
        ]);
        $service->changerMotDePasse($request->user(), $data['mot_de_passe_actuel'], $data['mot_de_passe']);
        $request->session()->regenerate();

        return redirect()->route('tableau-de-bord')->with('succes', 'Mot de passe modifié.');
    }
}
