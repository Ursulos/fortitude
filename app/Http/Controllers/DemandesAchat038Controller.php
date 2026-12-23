<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\DemandesAchat038;
use App\Services\ParametresAchats038;
use App\Support\AccesAchats038;
use App\Support\CatalogueAchats038;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class DemandesAchat038Controller extends Controller
{
    public function index(Request $request, DemandesAchat038 $demandes, ParametresAchats038 $parametres): View
    {
        $user = $request->user();
        abort_unless(AccesAchats038::voir($user), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(CatalogueAchats038::STATUTS))], 'agence_id' => ['nullable', 'integer'],
            'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d']]);
        $societe = SocieteActive::id($user);

        return view('achats038.index', ['resume' => $demandes->resume($user), 'aValider' => AccesAchats038::valider($user) ? $demandes->liste($user, ['a_valider' => 1])->limit(50)->get() : collect(),
            'demandes' => $demandes->liste($user, $f)->paginate(30)->withQueryString(), 'filtres' => $f, 'categories' => CatalogueAchats038::CATEGORIES, 'statuts' => CatalogueAchats038::STATUTS,
            'agences' => DB::table('agences')->where('societe_id', $societe)->orderBy('nom')->get(['id', 'code', 'nom']), 'peutDemander' => AccesAchats038::demander($user),
            'peutValider' => AccesAchats038::valider($user), 'peutVerifier' => AccesAchats038::verifier($user), 'voirTout' => AccesAchats038::voirTout($user),
            'limite' => AccesAchats038::demandeurLimite($user), 'aujourdhui' => now()->toDateString(), 'seuil' => $parametres->lire($societe)['seuil_approbation_auto']]);
    }

    public function create(Request $request, ParametresAchats038 $parametres): View
    {
        $user = $request->user();
        abort_unless(AccesAchats038::demander($user), 403);
        $societe = SocieteActive::id($user);

        return view('achats038.formulaire', ['categories' => CatalogueAchats038::CATEGORIES, 'urgences' => CatalogueAchats038::URGENCES, 'seuil' => $parametres->lire($societe)['seuil_approbation_auto'],
            'agences' => DB::table('agences')->where('societe_id', $societe)->where('actif', 1)->orderBy('nom')->get(['id', 'code', 'nom']), 'agenceParDefaut' => app(\App\Services\DemandeursAchat038::class)->agenceDe($user)]);
    }

    public function store(Request $request, DemandesAchat038 $demandes): RedirectResponse
    {
        $id = $demandes->creer($request->user(), $request->only(['objet', 'montant_estime', 'categorie', 'urgence', 'fournisseur', 'justification', 'agence_id']));
        $d = DB::table('demandes_achat_038')->where('id', $id)->first(['numero', 'statut']);

        return redirect()->route('achats.index')->with('succes', $d->statut === 'approuvee'
            ? 'Demande '.$d->numero.' approuvée automatiquement : vous pouvez acheter.'
            : 'Demande '.$d->numero.' envoyée à la direction. Vous la retrouvez ici dès qu’elle est validée.');
    }

    public function approuver(Request $request, int $demande, DemandesAchat038 $demandes): RedirectResponse
    {
        $demandes->approuver($request->user(), $demande, $request->input('montant_autorise'));

        return redirect()->route('achats.index')->with('succes', 'Demande approuvée : le demandeur peut acheter.');
    }

    public function refuser(Request $request, int $demande, DemandesAchat038 $demandes): RedirectResponse
    {
        $demandes->refuser($request->user(), $demande, $request->input('motif_decision'));

        return redirect()->route('achats.index')->with('succes', 'Demande refusée.');
    }

    public function annuler(Request $request, int $demande, DemandesAchat038 $demandes): RedirectResponse
    {
        $demandes->annuler($request->user(), $demande, $request->input('motif_decision'));

        return redirect()->route('achats.index')->with('succes', 'Demande annulée.');
    }

    public function acheter(Request $request, int $demande, DemandesAchat038 $demandes): RedirectResponse
    {
        $demandes->acheter($request->user(), $demande, $request->only(['montant_reel', 'reference_piece', 'achat_le']));

        return redirect()->route('achats.index')->with('succes', 'Achat déclaré. La direction vérifiera le justificatif.');
    }

    public function verifier(Request $request, int $demande, DemandesAchat038 $demandes): RedirectResponse
    {
        $demandes->verifier($request->user(), $demande);

        return redirect()->route('achats.index')->with('succes', 'Justificatif vérifié.');
    }
}
