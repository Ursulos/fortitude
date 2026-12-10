@csrf
@if(isset($client)) @method('PUT') @endif
<div class="field-grid">
    <div class="field"><label for="code">Code client *</label>
        <input id="code" name="code" maxlength="20" required value="{{ old('code', $client->code ?? '') }}">
        @error('code')<small class="field-error">{{ $message }}</small>@enderror
    </div>
    <div class="field"><label for="nom">Nom du client *</label>
        <input id="nom" name="nom" maxlength="200" required value="{{ old('nom', $client->nom ?? '') }}">
        @error('nom')<small class="field-error">{{ $message }}</small>@enderror
    </div>
    <div class="field"><label for="agence_id">Agence</label>
        <select id="agence_id" name="agence_id">
            <option value="">Sans agence</option>
            @foreach($agences as $id => $nom)
                <option value="{{ $id }}" @selected((string) old('agence_id', $client->agence_id ?? '') === (string) $id)>{{ $nom }}</option>
            @endforeach
        </select>
        @error('agence_id')<small class="field-error">{{ $message }}</small>@enderror
        <small><a href="{{ route('agences019.index') }}">Consulter les agences de cette société</a></small>
    </div>
    <div class="field"><label for="telephone">Téléphone</label>
        <input id="telephone" name="telephone" maxlength="60" value="{{ old('telephone', $client->telephone ?? '') }}">
        @error('telephone')<small class="field-error">{{ $message }}</small>@enderror
    </div>
    <div class="field"><label for="email">Adresse e-mail</label>
        <input id="email" type="email" name="email" maxlength="150" value="{{ old('email', $client->email ?? '') }}">
        @error('email')<small class="field-error">{{ $message }}</small>@enderror
    </div>
    <div class="field"><label for="actif">Statut *</label>
        <select id="actif" name="actif" required>
            <option value="1" @selected((string) old('actif', isset($client) ? (int) $client->actif : 1) === '1')>Actif</option>
            <option value="0" @selected((string) old('actif', isset($client) ? (int) $client->actif : 1) === '0')>Inactif</option>
        </select>
    </div>
</div>
<div class="field"><label for="observations">Observations</label>
    <textarea id="observations" name="observations" rows="4" maxlength="10000">{{ old('observations', $client->observations ?? '') }}</textarea>
    @error('observations')<small class="field-error">{{ $message }}</small>@enderror
</div>
<div class="form-actions"><button class="primary" type="submit">Enregistrer</button>
    <a href="{{ isset($client) ? route('clients.show', $client) : route('clients.index') }}">Annuler</a>
</div>
