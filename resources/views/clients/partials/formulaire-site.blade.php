<form class="crm360-form" method="post" action="{{ $mode === 'creer' ? route('clients.sites.store', $client) : route('clients.sites.update', [$client, $item->id]) }}">
    @csrf
    @if($mode !== 'creer') @method('PUT') @endif
    <label>Code site *<input required maxlength="40" name="code" value="{{ $item?->code ?? '' }}"></label>
    <label>Nom du site *<input required maxlength="150" name="nom" value="{{ $item?->nom ?? '' }}"></label>
    <label>Adresse<input maxlength="250" name="adresse" value="{{ $item?->adresse ?? '' }}"></label>
    <label>Commune<input maxlength="100" name="commune" value="{{ $item?->commune ?? '' }}"></label>
    <label>Ville<input maxlength="100" name="ville" value="{{ $item?->ville ?? '' }}"></label>
    <label>Informations non sensibles<textarea name="consignes_non_sensibles" rows="3" maxlength="2000">{{ $item?->consignes_non_sensibles ?? '' }}</textarea></label>
    <p class="muted">Ne pas saisir de codes d'accès, codes d'alarme, identifiants ou secrets.</p>
    <label>Statut<select name="actif"><option value="1" @selected($item === null || $item->actif)>Actif</option><option value="0" @selected($item !== null && !$item->actif)>Inactif</option></select></label>
    @if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
    <button class="primary" type="submit">Enregistrer le site</button>
</form>
