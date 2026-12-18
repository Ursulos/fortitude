<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AbonneAlarme035;
use App\Models\ContactUrgence035;
use App\Models\ContratClient;
use App\Models\SiteClient;
use App\Services\AbonnesAlarme035;
use App\Services\Alarmes035;
use App\Support\AccesAlarmes035;
use App\Support\CatalogueAlarmes035;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class AbonnesAlarme035Controller extends Controller
{
    private const CHAMPS = ['numero_abonne', 'contrat_id', 'transmetteur_reference', 'consignes_operateur'];

    public function index(Request $request, AbonnesAlarme035 $abonnes): View
    {
        abort_unless(AccesAlarmes035::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(array_keys(CatalogueAlarmes035::STATUTS_ABONNE))], 'q' => ['nullable', 'string', 'max:60']]);

        return view('alarmes035.abonnes', ['abonnes' => $abonnes->liste($f)->paginate(30)->withQueryString(), 'filtres' => $f, 'statuts' => CatalogueAlarmes035::STATUTS_ABONNE,
            'peutGerer' => AccesAlarmes035::gerer($request->user())]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesAlarmes035::gerer($request->user()), 403);
        $pris = AbonneAlarme035::query()->pluck('site_client_id')->all();
        $sites = SiteClient::query()->join('clients as c', 'c.id', '=', 'sites_clients.client_id')->where('sites_clients.actif', 1)->whereNotIn('sites_clients.id', $pris)
            ->orderBy('c.nom')->orderBy('sites_clients.nom')->get(['sites_clients.id', 'sites_clients.nom', 'sites_clients.ville', 'c.nom as client_nom', 'sites_clients.client_id']);

        return view('alarmes035.abonne_formulaire', ['sites' => $sites, 'contrats' => ContratClient::query()->orderBy('reference')->get(['id', 'reference', 'client_id'])]);
    }

    public function store(Request $request, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $a = $abonnes->creer($request->user(), $request->only(array_merge(['site_client_id'], self::CHAMPS)));

        return redirect()->route('operations.alarmes.abonnes.show', $a->id)->with('succes', 'Abonné '.$a->numero_abonne.' enregistré. Ajoutez ses contacts d’urgence et son mot de passe verbal.');
    }

    public function show(Request $request, int $abonne, Alarmes035 $alarmes): View
    {
        abort_unless(AccesAlarmes035::voir($request->user()), 403);
        $a = AbonneAlarme035::query()->join('sites_clients as s', 's.id', '=', 'abonnes_alarme_035.site_client_id')->join('clients as c', 'c.id', '=', 's.client_id')
            ->where('abonnes_alarme_035.id', $abonne)
            ->selectRaw('abonnes_alarme_035.id, abonnes_alarme_035.numero_abonne, abonnes_alarme_035.statut, abonnes_alarme_035.transmetteur_reference, abonnes_alarme_035.consignes_operateur, abonnes_alarme_035.contrat_id, (abonnes_alarme_035.mot_de_passe_chiffre IS NOT NULL) AS mot_de_passe_defini, s.nom AS site_nom, s.adresse, s.ville, c.nom AS client_nom, c.id AS client_id')
            ->first();
        abort_if($a === null, 404);
        $depuis = now()->subDays(30)->format('Y-m-d H:i:s');
        $stats = DB::table('alarmes_035')->where('abonne_id', $abonne)->where('recu_le', '>=', $depuis)
            ->selectRaw("COUNT(*) AS total, SUM(resultat = 'fausse_alarme') AS fausses")->first();

        return view('alarmes035.abonne_fiche', ['a' => $a, 'contacts' => ContactUrgence035::query()->where('abonne_id', $abonne)->orderBy('ordre')->get(),
            'alarmes' => $alarmes->liste(['abonne_id' => $abonne])->limit(30)->get(), 'total30' => (int) ($stats->total ?? 0), 'fausses30' => (int) ($stats->fausses ?? 0),
            'contrats' => ContratClient::query()->where('client_id', $a->client_id)->orderBy('reference')->get(['id', 'reference']), 'types' => CatalogueAlarmes035::TYPES, 'statuts' => CatalogueAlarmes035::STATUTS,
            'resultats' => CatalogueAlarmes035::RESULTATS, 'statutsAbonne' => CatalogueAlarmes035::STATUTS_ABONNE, 'liens' => CatalogueAlarmes035::LIENS,
            'seuil' => CatalogueAlarmes035::FAUSSES_ALARMES_SEUIL, 'peutGerer' => AccesAlarmes035::gerer($request->user()),
            'peutDefinir' => AccesAlarmes035::definirMotDePasse($request->user()), 'peutAfficher' => AccesAlarmes035::afficherMotDePasse($request->user())]);
    }

    public function update(Request $request, int $abonne, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $abonnes->modifier($request->user(), $abonne, $request->only(self::CHAMPS));

        return redirect()->route('operations.alarmes.abonnes.show', $abonne)->with('succes', 'Fiche abonné mise à jour.');
    }

    public function statut(Request $request, int $abonne, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $abonnes->changerStatut($request->user(), $abonne, (string) $request->input('statut'));

        return redirect()->route('operations.alarmes.abonnes.show', $abonne)->with('succes', 'État de l’abonnement enregistré.');
    }

    public function definirMotDePasse(Request $request, int $abonne, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $abonnes->definirMotDePasse($request->user(), $abonne, (string) $request->input('mot_de_passe_verbal'));

        return redirect()->route('operations.alarmes.abonnes.show', $abonne)->with('succes', 'Mot de passe verbal enregistré (chiffré).');
    }

    public function afficherMotDePasse(Request $request, int $abonne, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $alarme = $request->filled('alarme') ? (int) $request->input('alarme') : null;
        $clair = $abonnes->revelerMotDePasse($request->user(), $abonne, $alarme);
        $retour = $alarme !== null ? route('operations.alarmes.show', $alarme) : route('operations.alarmes.abonnes.show', $abonne);

        return redirect($retour)->with('mot_de_passe_verbal', $clair)->header('Cache-Control', 'no-store');
    }

    public function ajouterContact(Request $request, int $abonne, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $abonnes->ajouterContact($request->user(), $abonne, $request->only(['nom', 'telephone', 'lien']));

        return redirect()->route('operations.alarmes.abonnes.show', $abonne)->with('succes', 'Contact ajouté en dernier dans l’ordre d’appel.');
    }

    public function etatContact(Request $request, int $abonne, int $contact, AbonnesAlarme035 $abonnes): RedirectResponse
    {
        $data = $request->validate(['actif' => ['required', 'boolean']]);
        $abonnes->changerEtatContact($request->user(), $abonne, $contact, (bool) $data['actif']);

        return redirect()->route('operations.alarmes.abonnes.show', $abonne)->with('succes', 'Contact mis à jour.');
    }
}
