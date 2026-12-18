<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AbonneAlarme035;
use App\Services\Alarmes035;
use App\Support\AccesAlarmes035;
use App\Support\CatalogueAlarmes035;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class Alarmes035Controller extends Controller
{
    public function historique(Request $request, Alarmes035 $alarmes): View
    {
        abort_unless(AccesAlarmes035::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(CatalogueAlarmes035::STATUTS))], 'type' => ['nullable', Rule::in(array_keys(CatalogueAlarmes035::TYPES))],
            'resultat' => ['nullable', Rule::in(array_keys(CatalogueAlarmes035::RESULTATS))], 'abonne_id' => ['nullable', 'integer'], 'du' => ['nullable', 'date_format:Y-m-d'], 'au' => ['nullable', 'date_format:Y-m-d']]);

        return view('alarmes035.historique', ['alarmes' => $alarmes->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f, 'types' => CatalogueAlarmes035::TYPES, 'statuts' => CatalogueAlarmes035::STATUTS,
            'resultats' => CatalogueAlarmes035::RESULTATS, 'abonnes' => $this->abonnes(), 'peutTraiter' => AccesAlarmes035::traiter($request->user())]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesAlarmes035::traiter($request->user()), 403);

        return view('alarmes035.alarme_formulaire', ['abonnes' => $this->abonnes('actif'), 'types' => CatalogueAlarmes035::TYPES, 'maintenant' => now()->format('Y-m-d\TH:i')]);
    }

    public function store(Request $request, Alarmes035 $alarmes): RedirectResponse
    {
        $al = $alarmes->recevoir($request->user(), $request->only(['abonne_id', 'type', 'zone', 'recu_le']));

        return redirect()->route('operations.alarmes.show', $al->id)->with('succes', 'Alarme n° '.$al->id.' enregistrée : prenez-la en charge.');
    }

    public function show(Request $request, int $alarme, Alarmes035 $alarmes): View
    {
        abort_unless(AccesAlarmes035::voir($request->user()), 403);
        $d = $alarmes->detail($alarme);

        return view('alarmes035.alarme_detail', $d + ['types' => CatalogueAlarmes035::TYPES, 'statuts' => CatalogueAlarmes035::STATUTS, 'resultats' => CatalogueAlarmes035::RESULTATS,
            'actions' => CatalogueAlarmes035::ACTIONS, 'actionsSaisies' => CatalogueAlarmes035::ACTIONS_SAISIES, 'resultatsAppel' => CatalogueAlarmes035::RESULTATS_APPEL,
            'peutTraiter' => AccesAlarmes035::traiter($request->user()), 'peutMotDePasse' => AccesAlarmes035::afficherMotDePasse($request->user()), 'maintenant' => now()]);
    }

    public function prendre(Request $request, int $alarme, Alarmes035 $alarmes): RedirectResponse
    {
        $alarmes->prendreEnCharge($request->user(), $alarme);

        return redirect()->route('operations.alarmes.show', $alarme)->with('succes', 'Alarme prise en charge.');
    }

    public function action(Request $request, int $alarme, Alarmes035 $alarmes): RedirectResponse
    {
        $alarmes->journaliser($request->user(), $alarme, $request->only(['type', 'contact_id', 'resultat', 'commentaire']));

        return redirect()->route('operations.alarmes.show', $alarme)->with('succes', 'Action enregistrée au journal.');
    }

    public function cloture(Request $request, int $alarme, Alarmes035 $alarmes): RedirectResponse
    {
        $alarmes->cloturer($request->user(), $alarme, (string) $request->input('resultat'), $request->input('commentaire_cloture'));

        return redirect()->route('operations.alarmes.show', $alarme)->with('succes', 'Alarme clôturée.');
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    private function abonnes(?string $statut = null)
    {
        $q = AbonneAlarme035::query()->join('sites_clients as s', 's.id', '=', 'abonnes_alarme_035.site_client_id')->join('clients as c', 'c.id', '=', 's.client_id')
            ->orderBy('abonnes_alarme_035.numero_abonne');
        if ($statut !== null) {
            $q->where('abonnes_alarme_035.statut', $statut);
        }

        return $q->get(['abonnes_alarme_035.id', 'abonnes_alarme_035.numero_abonne', 's.nom as site_nom', 'c.nom as client_nom']);
    }
}
