@extends('layouts.app')
@section('title', $devis === null ? 'Nouveau devis' : 'Modifier '.$devis->numero)
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php
    $v = fn (string $k, $defaut = '') => old($k, $valeurs[$k] ?? $defaut);
    $lignes = old('lignes', $valeurs['lignes'] ?? []);
    if (count($lignes) === 0) { $lignes = array_fill(0, 3, ['frequence' => 'ponctuel', 'quantite' => '1', 'remise_pourcent' => '0', 'tva_pourcent' => '20']); }
@endphp
<main class="d25-page">
    <h1>{{ $devis === null ? 'Nouveau devis' : 'Modifier le devis '.$devis->numero }}</h1>
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $devis === null ? route('commercial.devis.store') : route('commercial.devis.update', $devis->id) }}" class="d25-form" id="d25-form">
        @csrf
        @if($devis !== null) @method('PUT') @endif
        <section class="d25-panel d25-grille">
            <label class="d25-large">Objet du devis<input type="text" name="objet" maxlength="200" value="{{ $v('objet') }}" required></label>
            <label>Opportunité
                <select name="opportunite_id"><option value="">—</option>
                    @foreach($opportunites as $o)<option value="{{ $o->id }}" @selected((int) $v('opportunite_id') === (int) $o->id)>{{ $o->titre }} ({{ $o->prospect }})</option>@endforeach
                </select></label>
            <label>Prospect
                <select name="prospect_id"><option value="">—</option>
                    @foreach($prospects as $p)<option value="{{ $p->id }}" @selected((int) $v('prospect_id') === (int) $p->id)>{{ $p->nom }}</option>@endforeach
                </select></label>
            <label>Client existant
                <select name="client_id"><option value="">—</option>
                    @foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) $v('client_id') === (int) $c->id)>{{ $c->nom }} ({{ $c->code }})</option>@endforeach
                </select></label>
            <label>Commercial
                <select name="commercial_id"><option value="">—</option>
                    @foreach($commerciaux as $c)<option value="{{ $c->id }}" @selected((int) $v('commercial_id') === (int) $c->id)>{{ $c->nom }}</option>@endforeach
                </select></label>
            <label>Date du devis<input type="date" name="date_devis" value="{{ $v('date_devis') }}" required></label>
            <label>Valable jusqu’au<input type="date" name="date_validite" value="{{ $v('date_validite') }}" required></label>
            <p class="d25-note d25-large">Choisissez une opportunité, ou un prospect, ou un client. Une opportunité renseigne automatiquement le prospect.</p>
        </section>

        <section class="d25-panel">
            <h2>Lignes</h2>
            <div class="d25-scroll"><table class="d25-table" id="d25-lignes">
                <thead><tr><th>Catalogue</th><th>Désignation</th><th>Fréquence</th><th>Qté</th><th>Prix unitaire HT</th><th>Remise %</th><th>TVA %</th><th>Total HT*</th><th></th></tr></thead>
                <tbody>
                @foreach($lignes as $i => $l)
                    @include('devis025.ligne', ['i' => $i, 'l' => $l, 'catalogue' => $catalogue, 'frequences' => $frequences])
                @endforeach
                </tbody>
            </table></div>
            <p><button type="button" id="d25-ajouter">Ajouter une ligne</button></p>
            <p class="d25-note">Fréquence : « ponctuel » = facturé une fois ; mensuel, trimestriel ou annuel = alimente le contrat. * Total indicatif ; le total officiel (arrondi au centime, ligne par ligne) est calculé à l’enregistrement.</p>
            <p class="d25-total">Total HT indicatif : <strong id="d25-total">0</strong></p>
        </section>

        <section class="d25-panel">
            <label class="d25-large">Conditions (paiement, délais, garanties)<textarea name="conditions" rows="4" maxlength="5000">{{ $v('conditions') }}</textarea></label>
        </section>
        <p><button type="submit" class="d25-bouton">Enregistrer le brouillon</button>
            <a href="{{ $devis === null ? route('commercial.devis.index') : route('commercial.devis.show', $devis->id) }}">Annuler</a></p>
    </form>
    <template id="d25-modele">@include('devis025.ligne', ['i' => '__INDEX__', 'l' => ['frequence' => 'ponctuel', 'quantite' => '1', 'remise_pourcent' => '0', 'tva_pourcent' => '20'], 'catalogue' => $catalogue, 'frequences' => $frequences])</template>
</main>
<script>
(function () {
    var corps = document.querySelector('#d25-lignes tbody');
    var modele = document.getElementById('d25-modele');
    var prochain = corps.querySelectorAll('tr').length;
    function num(v) { var n = parseFloat(String(v).replace(',', '.')); return isNaN(n) ? 0 : n; }
    function recalculer() {
        var total = 0;
        corps.querySelectorAll('tr').forEach(function (tr) {
            var q = num(tr.querySelector('[data-champ=quantite]').value), p = num(tr.querySelector('[data-champ=prix]').value), r = num(tr.querySelector('[data-champ=remise]').value);
            var ht = Math.round(q * p * (100 - r)) / 100;
            tr.querySelector('[data-champ=total]').textContent = ht.toLocaleString('fr-FR');
            total += ht;
        });
        document.getElementById('d25-total').textContent = total.toLocaleString('fr-FR') + ' Ar';
    }
    corps.addEventListener('input', recalculer);
    corps.addEventListener('change', function (e) {
        if (e.target.matches('[data-champ=catalogue]')) {
            var o = e.target.selectedOptions[0], tr = e.target.closest('tr');
            if (o && o.value) {
                tr.querySelector('[data-champ=designation]').value = o.dataset.nom;
                tr.querySelector('[data-champ=frequence]').value = o.dataset.frequence;
                tr.querySelector('[data-champ=prix]').value = o.dataset.prix;
                tr.querySelector('[data-champ=tva]').value = o.dataset.tva;
            }
        }
        recalculer();
    });
    corps.addEventListener('click', function (e) {
        if (e.target.matches('[data-supprimer]')) { e.target.closest('tr').remove(); recalculer(); }
    });
    document.getElementById('d25-ajouter').addEventListener('click', function () {
        corps.insertAdjacentHTML('beforeend', modele.innerHTML.replace(/__INDEX__/g, String(prochain++)));
        recalculer();
    });
    recalculer();
})();
</script>
@endsection
