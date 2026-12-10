@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021i.css') }}?v=1">
@php
    $nombre = static fn($n) => number_format((float)$n,2,',',' ');
@endphp
<main class="st21">
    <header class="st21-header"><div><p class="st21-eyebrow">PARC INSTALLÉ PAR CLIENT</p>
        <h1>{{ $fiche->code }} — {{ $fiche->nom }}</h1>
        <p>Matériel actuellement affecté au client, net des retours liés aux résiliations et retraits.</p></div>
        <a href="{{ route('stock021i.index') }}">Retour au stock</a></header>
    <details class="st21-section" open><summary>Matériel actuellement installé <small>{{ $installations->count() }} référence(s)/site(s)</small></summary>
        <div class="st21-body st21-table"><table><thead><tr><th>Article</th><th>Site</th><th>Quantité</th></tr></thead><tbody>
            @forelse($installations as $r)<tr><td>{{ $r->reference }} — {{ $r->designation }}</td><td>{{ $r->site_nom ?? 'Site non précisé' }}</td><td>{{ $nombre($r->installe) }}</td></tr>
            @empty<tr><td colspan="3">Aucun matériel actuellement installé chez ce client.</td></tr>@endforelse
        </tbody></table></div>
    </details>
    <details class="st21-section"><summary>Séries identifiées <small>{{ $series->count() }} équipement(s)</small></summary>
        <div class="st21-body st21-table"><table><thead><tr><th>Article</th><th>Site n°</th><th>Numéro de série</th></tr></thead><tbody>
            @forelse($series as $s)<tr><td>{{ $s->designation }}</td><td>{{ $s->site_client_id_021i ?? '—' }}</td><td>{{ $s->numero_serie }}</td></tr>
            @empty<tr><td colspan="3">Aucun numéro de série actif.</td></tr>@endforelse
        </tbody></table></div></details>
    <details class="st21-section"><summary>Historique d'installation et de retrait</summary><div class="st21-body st21-table">
        <table><thead><tr><th>Date</th><th>Opération</th><th>Article</th><th>Quantité</th><th>Série</th><th>Bon</th><th>Dossier de résiliation</th></tr></thead><tbody>
        @forelse($historique as $m)<tr><td>{{ $m->date_mouvement }}</td><td>{{ \App\Services\StockMateriel021I::LIBELLES[$m->type] ?? $m->type }}</td><td>{{ $m->article_reference }} · {{ $m->article_designation }}</td><td>{{ $nombre($m->quantite) }}</td><td>{{ $m->numero_serie ?? '—' }}</td><td>{{ $m->reference_document ?? '—' }}</td><td>{{ $m->resiliation_id_021i ?? '—' }}</td></tr>
        @empty<tr><td colspan="7">Aucun historique.</td></tr>@endforelse
        </tbody></table>{{ $historique->links() }}</div></details>
</main>
@endsection
