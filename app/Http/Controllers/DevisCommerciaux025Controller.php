<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AccepterDevis025Request;
use App\Http\Requests\AnnulerDevis025Request;
use App\Http\Requests\ConvertirDevis025Request;
use App\Http\Requests\EnregistrerDevis025Request;
use App\Http\Requests\RefuserDevis025Request;
use App\Models\Client;
use App\Models\ContratClient;
use App\Models\DevisCommercial025;
use App\Models\Opportunite;
use App\Models\Prospect;
use App\Services\DevisCommerciaux025;
use App\Support\AccesDevis025;
use App\Support\CalculDevis025;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class DevisCommerciaux025Controller extends Controller
{
    public function index(Request $request, DevisCommerciaux025 $service): View
    {
        abort_unless(AccesDevis025::voir($request->user()), 403);
        $f = $request->validate([
            'statut' => ['nullable', Rule::in(DevisCommerciaux025::STATUTS_AFFICHES)],
            'annee' => ['nullable', 'integer', 'between:2000,2100'],
            'opportunite_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:60'],
        ]);
        $annee = (int) ($f['annee'] ?? date('Y'));
        // « annee » absent = année en cours ; « annee » vide = toutes les années pour la liste.
        $anneeListe = $request->has('annee') ? ($f['annee'] ?? null) : $annee;
        return view('devis025.index', [
            'devis' => $service->requete(['annee' => $anneeListe] + $f)->paginate(25)->withQueryString(),
            'synthese' => $service->synthese($annee),
            'annee' => $annee, 'filtres' => $f,
            'statuts' => DevisCommerciaux025::STATUTS_AFFICHES,
            'peutEcrire' => AccesDevis025::ecrire($request->user()),
        ]);
    }

    public function relances(Request $request, \App\Services\RelancesDevis027 $relances): View
    {
        abort_unless(AccesDevis025::voir($request->user()), 403);
        $f = $request->validate(['categorie' => ['nullable', Rule::in(array_keys(\App\Services\RelancesDevis027::CATEGORIES))]]);
        $liste = $relances->liste($f['categorie'] ?? null)->paginate(25)->withQueryString();
        $comptes = \App\Services\RelancesDevis027::comptesParSociete(SocieteActive::id($request->user()))[SocieteActive::id($request->user())] ?? ['a_relancer' => 0, 'a_cloturer' => 0];
        return view('devis025.relances', [
            'devis' => $liste, 'categorie' => $f['categorie'] ?? null, 'comptes' => $comptes,
            'categories' => \App\Services\RelancesDevis027::CATEGORIES, 'canaux' => \App\Services\RelancesDevis027::CANAUX,
            'peutEcrire' => AccesDevis025::ecrire($request->user()),
        ]);
    }

    public function relancer(\App\Http\Requests\RelancerDevis027Request $request, int $devis, \App\Services\RelancesDevis027 $relances): RedirectResponse
    {
        $relances->enregistrer($request->user(), $devis, $request->validated());
        return redirect($request->input('retour') === 'liste' ? route('commercial.devis.relances') : route('commercial.devis.show', $devis))
            ->with('succes', 'Relance enregistrée.');
    }

    public function create(Request $request): View
    {
        abort_unless(AccesDevis025::ecrire($request->user()), 403);
        $prefill = ['objet' => '', 'opportunite_id' => null, 'date_devis' => now()->toDateString(),
            'date_validite' => now()->addDays(DevisCommerciaux025::VALIDITE_JOURS)->toDateString(),
            'conditions' => "Paiement : à définir.\nDélai de réalisation : à définir.", 'lignes' => []];
        $opportunite = $request->integer('opportunite');
        if ($opportunite > 0 && ($o = Opportunite::query()->find($opportunite)) !== null) {
            $prefill['objet'] = (string) $o->titre;
            $prefill['opportunite_id'] = (int) $o->id;
        }
        return view('devis025.formulaire', $this->donneesFormulaire($request) + ['devis' => null, 'valeurs' => $prefill]);
    }

    public function store(EnregistrerDevis025Request $request, DevisCommerciaux025 $service): RedirectResponse
    {
        [$entete, $lignes] = $request->donnees();
        $devis = $service->creer($request->user(), $entete, $lignes);
        return redirect()->route('commercial.devis.show', $devis->id)->with('succes', 'Devis '.$devis->numero.' enregistré en brouillon.');
    }

    public function show(Request $request, int $devis, DevisCommerciaux025 $service): View
    {
        abort_unless(AccesDevis025::voir($request->user()), 403);
        $d = $service->requete([])->where('devis_commerciaux_025.id', $devis)->firstOrFail();
        $lignes = $service->lignes($devis);
        $peutEcrire = AccesDevis025::ecrire($request->user());
        $recurrent = CalculDevis025::aRecurrent($lignes);
        $societe = SocieteActive::id($request->user());
        $apercu = [];
        if ($recurrent) {
            foreach (array_keys(CalculDevis025::PERIODICITES) as $p) {
                $apercu[$p] = CalculDevis025::montantParPeriode($lignes, $p);
            }
        }
        return view('devis025.show', [
            'devis' => $d, 'lignes' => $lignes, 'peutEcrire' => $peutEcrire, 'statutEffectif' => $d->statutEffectif(),
            'opportunite' => $d->opportunite_id === null ? null : Opportunite::query()->find((int) $d->opportunite_id),
            'contrat' => $d->contrat_id === null ? null : ContratClient::query()->find((int) $d->contrat_id),
            'parent' => $d->devis_parent_id === null ? null : DevisCommercial025::query()->find((int) $d->devis_parent_id),
            'recurrent' => $recurrent, 'apercu' => $apercu,
            'periodiciteSuggeree' => CalculDevis025::periodiciteSuggeree($lignes),
            'ponctuel' => CalculDevis025::totalPonctuel($lignes),
            'peutConvertir' => $peutEcrire && $d->statut === 'accepte' && $d->contrat_id === null && $recurrent
                && ModulesSocietes022::autoriseDansSociete($request->user(), $societe, 'contrats', true),
            'peutCreerClient' => Gate::forUser($request->user())->allows('create', Client::class)
                && ModulesSocietes022::autoriseDansSociete($request->user(), $societe, 'clients', true),
            'prospect' => $d->prospect_id === null ? null : Prospect::query()->find((int) $d->prospect_id),
            'clients' => $d->client_id === null && $peutEcrire ? Client::query()->where('actif', 1)->orderBy('nom')->limit(500)->get(['id', 'code', 'nom']) : collect(),
            'commerciaux' => $peutEcrire ? DB::table('commerciaux')->where('societe_id', $societe)->where('actif', 1)->orderBy('nom')->get(['id', 'nom']) : collect(),
            'commercialNom' => $d->commercial_id === null ? null : DB::table('commerciaux')->where('societe_id', $societe)->where('id', $d->commercial_id)->value('nom'),
            'facturation' => $d->statut === 'accepte'
                ? ['ponctuel' => app(\App\Services\FacturationDevis026::class)->ponctuel($devis), 'facture' => app(\App\Services\FacturationDevis026::class)->factureDe($devis)]
                : ['ponctuel' => ['lignes' => [], 'ht' => '0.00', 'tva' => '0.00'], 'facture' => null],
            'tranches' => $d->statut === 'accepte' ? app(\App\Services\FacturationDevis026::class)->tranches($devis) : [],
            'situation' => $d->statut === 'accepte' ? app(\App\Services\FacturationDevis026::class)->situation($devis) : null,
            'relances' => app(\App\Services\RelancesDevis027::class)->historique($devis),
            'canaux' => \App\Services\RelancesDevis027::CANAUX,
            'peutFacturer' => \App\Support\AccesComptable::ecrire($request->user())
                && ModulesSocietes022::autoriseDansSociete($request->user(), $societe, 'facturation', true),
        ]);
    }

    public function edit(Request $request, int $devis, DevisCommerciaux025 $service): View|RedirectResponse
    {
        abort_unless(AccesDevis025::ecrire($request->user()), 403);
        $d = DevisCommercial025::query()->findOrFail($devis);
        if ($d->statut !== 'brouillon') {
            return redirect()->route('commercial.devis.show', $devis)->withErrors(['devis' => 'Seul un devis en brouillon se modifie : créez une révision.']);
        }
        $valeurs = ['objet' => $d->objet, 'opportunite_id' => $d->opportunite_id, 'prospect_id' => $d->prospect_id,
            'client_id' => $d->client_id, 'commercial_id' => $d->commercial_id, 'date_devis' => (string) $d->date_devis,
            'date_validite' => (string) $d->date_validite, 'conditions' => $d->conditions,
            'lignes' => array_map(static fn (array $l): array => $l + [
                'tva_pourcent' => (string) BigDecimal::of((string) $l['tva_taux'])->multipliedBy('100')->toScale(2, RoundingMode::HalfUp),
            ], $service->lignes($devis))];
        return view('devis025.formulaire', $this->donneesFormulaire($request) + ['devis' => $d, 'valeurs' => $valeurs]);
    }

    public function update(EnregistrerDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        [$entete, $lignes] = $request->donnees();
        $d = $service->modifier($request->user(), $devis, $entete, $lignes);
        return redirect()->route('commercial.devis.show', $d->id)->with('succes', 'Devis '.$d->numero.' mis à jour.');
    }

    public function envoyer(Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->envoyer($request->user(), $devis);
        return $this->retour($devis, 'Devis marqué comme envoyé.');
    }

    public function accepter(AccepterDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->accepter($request->user(), $devis, $request->validated());
        return $this->retour($devis, 'Devis accepté. Vous pouvez maintenant le convertir en contrat.');
    }

    public function refuser(RefuserDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->refuser($request->user(), $devis, (string) $request->validated('motif'), $request->boolean('opportunite_perdue'));
        return $this->retour($devis, 'Devis refusé par le client.');
    }

    public function annuler(AnnulerDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->annuler($request->user(), $devis, (string) $request->validated('motif'));
        return $this->retour($devis, 'Devis annulé.');
    }

    public function attribuer(Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $v = $request->validate(['commercial_id' => ['nullable', 'integer']]);
        $service->attribuerCommercial($request->user(), $devis, ($v['commercial_id'] ?? null) === null ? null : (int) $v['commercial_id']);
        return $this->retour($devis, 'Commercial en charge enregistré.');
    }

    public function dupliquer(Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $copie = $service->dupliquer($request->user(), $devis);
        return redirect()->route('commercial.devis.edit', $copie->id)
            ->with('succes', 'Révision '.$copie->numero.' créée en brouillon : ajustez-la puis envoyez-la.');
    }

    public function convertir(ConvertirDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $contrat = $service->convertir($request->user(), $devis, $request->validated() + ['creer_client' => $request->boolean('creer_client')]);
        return redirect()->route('contrats.show', $contrat->id)->with('succes', 'Contrat '.$contrat->reference.' créé en brouillon à partir du devis.');
    }

    public function imprimer(Request $request, int $devis, DevisCommerciaux025 $service): View
    {
        abort_unless(AccesDevis025::voir($request->user()), 403);
        $d = $service->requete([])->where('devis_commerciaux_025.id', $devis)->firstOrFail();
        $societe = SocieteActive::id($request->user());
        $prospect = $d->prospect_id === null ? null : Prospect::query()->find((int) $d->prospect_id);
        $client = $d->client_id === null ? null : Client::query()->find((int) $d->client_id);
        return view('devis025.imprimer', [
            'devis' => $d, 'lignes' => $service->lignes($devis), 'statutEffectif' => $d->statutEffectif(),
            'societeNom' => (string) DB::table('societes')->where('id', $societe)->value('nom'),
            'destinataire' => $client ?? $prospect,
            'contactNom' => $prospect?->contact_nom,
        ]);
    }

    private function retour(int $devis, string $message): RedirectResponse
    {
        return redirect()->route('commercial.devis.show', $devis)->with('succes', $message);
    }

    /** @return array<string, mixed> */
    private function donneesFormulaire(Request $request): array
    {
        $societe = SocieteActive::id($request->user());
        return [
            'opportunites' => DB::table('opportunites as o')->join('prospects as p', 'p.id', '=', 'o.prospect_id')
                ->where('o.societe_id', $societe)->whereNotIn('o.etape', ['gagne', 'perdu'])
                ->orderByDesc('o.id')->limit(200)->get(['o.id', 'o.titre', 'p.nom as prospect']),
            'prospects' => Prospect::query()->orderBy('nom')->limit(300)->get(['id', 'nom']),
            'clients' => Client::query()->where('actif', 1)->orderBy('nom')->limit(500)->get(['id', 'code', 'nom']),
            'commerciaux' => DB::table('commerciaux')->where('societe_id', $societe)->where('actif', 1)->orderBy('nom')->get(['id', 'nom']),
            'catalogue' => DB::table('catalogue_references_021')->where('societe_id', $societe)->where('actif', 1)
                ->orderBy('nom')->limit(500)->get(['id', 'code', 'nom', 'frequence', 'prix_ht', 'tva_taux']),
            'frequences' => CalculDevis025::FREQUENCES,
        ];
    }
}
