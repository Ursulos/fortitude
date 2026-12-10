<form class="crm360-form" method="post" action="{{ $mode === 'creer' ? route('clients.contacts.store', $client) : route('clients.contacts.update', [$client, $item->id]) }}">
    @csrf
    @if($mode !== 'creer') @method('PUT') @endif
    <label>Nom *<input required maxlength="150" name="nom" value="{{ $item?->nom ?? '' }}"></label>
    <label>Fonction<input maxlength="100" name="fonction" value="{{ $item?->fonction ?? '' }}"></label>
    <label>Téléphone<input maxlength="60" name="telephone" value="{{ $item?->telephone ?? '' }}"></label>
    <label>E-mail<input type="email" maxlength="150" name="email" value="{{ $item?->email ?? '' }}"></label>
    <label>Type de contact<select name="type_contact"><option value="">Non précisé</option>
        @foreach(['decisionnaire'=>'Décisionnaire','administratif'=>'Administratif','technique'=>'Technique','facturation'=>'Facturation','autre'=>'Autre'] as $val=>$lib)
            <option value="{{ $val }}" @selected($item?->type_contact === $val)>{{ $lib }}</option>
        @endforeach
    </select></label>
    <label>Canal préféré<select name="canal_prefere"><option value="">Non précisé</option>
        @foreach(['telephone'=>'Téléphone','email'=>'E-mail','visite'=>'Visite','aucun'=>'Aucun'] as $val=>$lib)
            <option value="{{ $val }}" @selected($item?->canal_prefere === $val)>{{ $lib }}</option>
        @endforeach
    </select></label>
    <label>Autorisation de contact<select name="contact_autorise"><option value="">Non renseignée</option><option value="1" @selected($item?->contact_autorise === true)>Oui</option><option value="0" @selected($item?->contact_autorise === false)>Non</option></select></label>
    <label>Source du consentement<input maxlength="120" name="consentement_source" value="{{ $item?->consentement_source ?? '' }}"></label>
    <label>Date du consentement<input type="datetime-local" name="consentement_date" value="{{ $item?->consentement_date?->format('Y-m-d\TH:i') ?? '' }}"></label>
    <label>Contact principal<select name="est_principal"><option value="0" @selected(!$item?->est_principal)>Non</option><option value="1" @selected((bool) $item?->est_principal)>Oui</option></select></label>
    <label>Statut<select name="actif"><option value="1" @selected($item === null || $item->actif)>Actif</option><option value="0" @selected($item !== null && !$item->actif)>Inactif</option></select></label>
    @if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
    <button class="primary" type="submit">Enregistrer le contact</button>
</form>
