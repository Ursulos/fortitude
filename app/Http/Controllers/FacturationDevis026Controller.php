<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\FacturerDevis026Request;
use App\Models\Client;
use App\Models\DevisCommercial025;
use App\Models\Facture;
use App\Models\Prospect;
use App\Services\FacturationDevis026;
use App\Support\AccesComptable;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class FacturationDevis026Controller extends Controller
{
    public function index(Request $request, FacturationDevis026 $service): View
    {
        abort_unless(AccesComptable::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(['a_facturer', 'partiel', 'solde', 'facture'])]]);
        $statut = $request->has('statut') ? ($f['statut'] ?? null) : 'a_facturer';
        return view('devis026.liste', [
            'devis' => $service->requete($statut)->paginate(25)->withQueryString(),
            'statut' => $statut,
            'peutEcrire' => AccesComptable::ecrire($request->user()),
        ]);
    }

    public function create(Request $request, int $devis, FacturationDevis026 $service): View|RedirectResponse
    {
        abort_unless(AccesComptable::ecrire($request->user()), 403);
        $d = $service->requete()->where('devis_commerciaux_025.id', $devis)->firstOrFail();
        if (\Brick\Math\BigDecimal::of((string) $d->reste_ht)->isLessThanOrEqualTo(0)) {
            return redirect()->route('factures.devis.index')->withErrors(['devis' => 'Ce devis est entièrement facturé (dernière facture '.$d->facture_numero.').']);
        }
        $societe = SocieteActive::id($request->user());
        return view('devis026.facturer', [
            'devis' => $d, 'ponctuel' => $service->ponctuel($devis), 'situation' => $service->situation($devis), 'tranches' => $service->tranches($devis),
            'clients' => $d->client_id === null ? Client::query()->where('actif', 1)->orderBy('nom')->limit(500)->get(['id', 'code', 'nom']) : collect(),
            'prospect' => $d->prospect_id === null ? null : Prospect::query()->find((int) $d->prospect_id),
            'peutCreerClient' => Gate::forUser($request->user())->allows('create', Client::class)
                && ModulesSocietes022::autoriseDansSociete($request->user(), $societe, 'clients', true),
        ]);
    }

    public function store(FacturerDevis026Request $request, int $devis, FacturationDevis026 $service): RedirectResponse
    {
        $facture = $service->facturer($request->user(), $devis, $request->validated() + ['creer_client' => $request->boolean('creer_client')]);
        return redirect()->route('factures.show', $facture->id)->with('succes', 'Facture '.$facture->numero.' créée à partir du devis.');
    }
}
