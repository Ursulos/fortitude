@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="/css/client360.css">
<p><a href="{{ route('clients.show', $client) }}">Retour à la fiche client</a></p>
<div class="page-heading">
    <div><h1>{{ $client->nom }}</h1><p class="muted">Client 360° · {{ $client->code }} · {{ $client->actif ? 'Actif' : 'Inactif' }}</p></div>
    <div class="heading-actions">
        @can('viewAny', \App\Models\RecouvrementDossier::class)
            <a class="button-link" href="{{ route('recouvrement.show', $client) }}">Recouvrement</a>
        @endcan
        @can('update', $client)<a class="button-link" href="{{ route('clients.edit', $client) }}">Modifier le client</a>@endcan
    </div>
</div>

<section class="detail-panel crm360-wide">
    <h2>Identité et situation financière</h2>
    <dl class="detail-list">
        <dt>Code client</dt><dd>{{ $client->code }}</dd>
        <dt>Téléphone</dt><dd>{{ $client->telephone ?: 'Non renseigné' }}</dd>
        <dt>E-mail</dt><dd>{{ $client->email ?: 'Non renseigné' }}</dd>
        <dt>Impayé échu</dt><dd class="money">{{ \App\Support\Montant::afficher($situation->impaye_echu ?? null) }}</dd>
        <dt>Non échu</dt><dd class="money">{{ \App\Support\Montant::afficher($situation->non_echu ?? null) }}</dd>
        <dt>Total dû</dt><dd class="money">{{ \App\Support\Montant::afficher($situation->total_du ?? null) }}</dd>
        <dt>Crédit disponible</dt><dd class="money">{{ \App\Support\Montant::afficher($situation->credit_client_disponible ?? null) }}</dd>
    </dl>
    <p class="muted">Situation issue exclusivement de la vue financière V2, calculée à la date de consultation.</p>
</section>

<div class="crm360-grid">
<section class="detail-panel crm360-wide">
    <h2>Contacts ({{ $contacts->count() }})</h2>
    @forelse($contacts as $contact)
        <div class="crm360-record">
            <strong>{{ $contact->nom }}</strong>
            @if($contact->est_principal)<span class="status">Principal</span>@endif
            @unless($contact->actif)<span class="status">Inactif</span>@endunless
            <p>{{ $contact->fonction ?: $contact->type_contact ?: 'Fonction non renseignée' }}</p>
            <p>{{ $contact->telephone ?: 'Téléphone non renseigné' }} · {{ $contact->email ?: 'E-mail non renseigné' }}</p>
            <p class="muted">Canal : {{ $contact->canal_prefere ?: 'Non défini' }} · Contact autorisé : {{ $contact->contact_autorise === null ? 'Non renseigné' : ($contact->contact_autorise ? 'Oui' : 'Non') }}</p>
            @can('update', $client)
            <details><summary>Modifier le contact</summary>
                @include('clients.partials.formulaire-contact', ['mode' => 'modifier', 'item' => $contact])
            </details>
            @endcan
        </div>
    @empty
        <p class="muted">Aucun contact enregistré.</p>
    @endforelse
    @can('update', $client)
        <details class="crm360-new"><summary>Ajouter un contact</summary>
            @include('clients.partials.formulaire-contact', ['mode' => 'creer', 'item' => null])
        </details>
    @endcan
</section>
<section class="detail-panel crm360-wide">
    <h2>Sites ({{ $sites->count() }})</h2>
    @forelse($sites as $site)
        <div class="crm360-record">
            <strong>{{ $site->nom }}</strong> <span class="muted">{{ $site->code }}</span>
            @unless($site->actif)<span class="status">Inactif</span>@endunless
            <p>{{ $site->adresse ?: 'Adresse non renseignée' }} · {{ $site->commune }} {{ $site->ville }}</p>
            @if($site->consignes_non_sensibles)<p class="pre-wrap">{{ $site->consignes_non_sensibles }}</p>@endif
            @can('update', $client)
            <details><summary>Modifier le site</summary>
                @include('clients.partials.formulaire-site', ['mode' => 'modifier', 'item' => $site])
            </details>
            @endcan
        </div>
    @empty
        <p class="muted">Aucun site enregistré.</p>
    @endforelse
    @can('update', $client)
        <details class="crm360-new"><summary>Ajouter un site</summary>
            @include('clients.partials.formulaire-site', ['mode' => 'creer', 'item' => null])
        </details>
    @endcan
</section>
</div>
<section class="detail-panel crm360-wide">
    <h2>Chronologie des opérations existantes</h2>
    <p class="muted">Derniers événements liés au client : factures, paiements associés à une facture connue, avoirs, réclamations et actions de recouvrement. Maximum 40 événements affichés. Les paiements sans facture connue ne sont pas attribués automatiquement.</p>
    <div class="table-scroll"><table><thead><tr><th>Date</th><th>Origine</th><th>Détail</th></tr></thead><tbody>
    @forelse($evenements as $evenement)
        <tr><td>{{ $evenement['date'] }}</td><td>{{ $evenement['type'] }}</td><td class="pre-wrap">{{ $evenement['detail'] }}</td></tr>
    @empty
        <tr><td colspan="3">Aucune opération enregistrée.</td></tr>
    @endforelse
    </tbody></table></div>
</section>
@endsection
