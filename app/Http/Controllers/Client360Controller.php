<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\GererFicheClient360;
use App\Http\Requests\EnregistrerContactClientRequest;
use App\Http\Requests\EnregistrerSiteClientRequest;
use App\Models\Client;
use App\Models\ContactClient;
use App\Models\SiteClient;
use App\Services\ChronologieClient360;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class Client360Controller extends Controller
{
    public function show(Request $request, Client $client, ChronologieClient360 $chronologie): View
    {
        Gate::authorize('view', $client);
        $societe = SocieteActive::id($request->user());
        $contacts = ContactClient::query()->where('client_id', $client->id)
            ->orderByDesc('est_principal')->orderBy('nom')->get();
        $sites = SiteClient::query()->where('client_id', $client->id)->orderBy('nom')->get();
        $situation = DB::table('v_recouvrement_clients')
            ->where('societe_id', $societe)->where('client_id', $client->id)->first();
        return view('clients.fiche-360', [
            'client' => $client, 'contacts' => $contacts, 'sites' => $sites,
            'situation' => $situation, 'evenements' => $chronologie->pourClient($client),
        ]);
    }

    public function storeContact(EnregistrerContactClientRequest $request, Client $client,
        GererFicheClient360 $gestion): RedirectResponse
    {
        $gestion->enregistrerContact($client, $request->validated());
        return redirect()->route('clients.360', $client)->with('succes', 'Contact enregistré.');
    }

    public function updateContact(EnregistrerContactClientRequest $request, Client $client,
        int $contact, GererFicheClient360 $gestion): RedirectResponse
    {
        $element = ContactClient::query()->where('client_id', $client->id)->findOrFail($contact);
        $gestion->enregistrerContact($client, $request->validated(), $element);
        return redirect()->route('clients.360', $client)->with('succes', 'Contact modifié.');
    }

    public function storeSite(EnregistrerSiteClientRequest $request, Client $client,
        GererFicheClient360 $gestion): RedirectResponse
    {
        $gestion->enregistrerSite($client, $request->validated());
        return redirect()->route('clients.360', $client)->with('succes', 'Site enregistré.');
    }

    public function updateSite(EnregistrerSiteClientRequest $request, Client $client,
        int $site, GererFicheClient360 $gestion): RedirectResponse
    {
        $element = SiteClient::query()->where('client_id', $client->id)->findOrFail($site);
        $gestion->enregistrerSite($client, $request->validated(), $element);
        return redirect()->route('clients.360', $client)->with('succes', 'Site modifié.');
    }
}
