<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GestionGarde030Request;
use App\Models\PosteGarde030;
use App\Services\PostesGarde030;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class PostesGarde030Controller extends Controller
{
    private const CHAMPS = ['client_id', 'site_client_id', 'contrat_id', 'nom', 'type', 'consignes', 'effectif_requis'];

    public function index(Request $request, PostesGarde030 $postes): View
    {
        abort_unless(AccesGardiennage030::voir($request->user()), 403);
        $f = $request->validate(['actif' => ['nullable', 'in:0,1'], 'client_id' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:60']]);
        return view('gardiennage030.postes', ['postes' => $postes->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f,
            'peutGerer' => AccesGardiennage030::gerer($request->user()), 'types' => PostesGarde030::TYPES, 'clients' => $this->listes($request)['clients']]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        return view('gardiennage030.poste_formulaire', $this->listes($request) + ['poste' => null, 'valeurs' => ['type' => 'gardiennage', 'effectif_requis' => 1], 'types' => PostesGarde030::TYPES]);
    }

    public function store(GestionGarde030Request $request, PostesGarde030 $postes): RedirectResponse
    {
        $p = $postes->creer($request->user(), $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.postes')->with('succes', 'Poste « '.$p->nom.' » enregistré.');
    }

    public function edit(Request $request, int $poste): View
    {
        abort_unless(AccesGardiennage030::gerer($request->user()), 403);
        $p = PosteGarde030::query()->findOrFail($poste);
        return view('gardiennage030.poste_formulaire', $this->listes($request) + ['poste' => $p, 'valeurs' => $p->getAttributes(), 'types' => PostesGarde030::TYPES]);
    }

    public function update(GestionGarde030Request $request, int $poste, PostesGarde030 $postes): RedirectResponse
    {
        $postes->modifier($request->user(), $poste, $request->only(self::CHAMPS));
        return redirect()->route('operations.garde.postes')->with('succes', 'Poste mis à jour.');
    }

    public function basculer(GestionGarde030Request $request, int $poste, PostesGarde030 $postes): RedirectResponse
    {
        $postes->basculer($request->user(), $poste, $request->boolean('actif'));
        return redirect()->route('operations.garde.postes')->with('succes', $request->boolean('actif') ? 'Poste réactivé.' : 'Poste désactivé.');
    }

    /** @return array<string, mixed> */
    private function listes(Request $request): array
    {
        $s = SocieteActive::id($request->user());
        return [
            'clients' => DB::table('clients')->where('societe_id', $s)->orderBy('nom')->limit(500)->get(['id', 'nom']),
            'sites' => DB::table('sites_clients as si')->join('clients as c', 'c.id', '=', 'si.client_id')->where('si.societe_id', $s)->orderBy('c.nom')->orderBy('si.nom')->limit(1000)->get(['si.id', 'si.nom', 'c.nom as client_nom']),
            'contrats' => DB::table('contrats_clients')->where('societe_id', $s)->orderBy('reference')->limit(1000)->get(['id', 'reference', 'objet']),
        ];
    }
}
