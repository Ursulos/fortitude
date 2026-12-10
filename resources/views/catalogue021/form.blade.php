<div class="c021-formgrid">
    <div class="c021-field"><label for="c021-code">Référence *</label>
        <input id="c021-code" name="code" maxlength="30" pattern="[A-Za-z0-9][A-Za-z0-9._-]*" value="{{ old('code', $element->code ?? '') }}" required>
        @error('code')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-nom">Désignation *</label>
        <input id="c021-nom" name="nom" maxlength="160" value="{{ old('nom', $element->nom ?? '') }}" required>
        @error('nom')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-categorie">Catégorie</label>
        <input id="c021-categorie" name="categorie" maxlength="80" value="{{ old('categorie', $element->categorie ?? '') }}">
        @error('categorie')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-nature">Nature *</label>
        <select id="c021-nature" name="nature" required>
            @foreach(['service' => 'Service / prestation', 'produit' => 'Produit'] as $valeur => $libelle)
                <option value="{{ $valeur }}" @selected(old('nature', $element->nature ?? 'service') === $valeur)>{{ $libelle }}</option>
            @endforeach
        </select>
        @error('nature')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-frequence">Facturation prévue *</label>
        <select id="c021-frequence" name="frequence" required>
            @foreach(['ponctuel' => 'Ponctuelle', 'mensuel' => 'Mensuelle', 'trimestriel' => 'Trimestrielle', 'annuel' => 'Annuelle'] as $valeur => $libelle)
                <option value="{{ $valeur }}" @selected(old('frequence', $element->frequence ?? 'ponctuel') === $valeur)>{{ $libelle }}</option>
            @endforeach
        </select>
        @error('frequence')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-unite">Unité *</label>
        <select id="c021-unite" name="unite" required>
            @foreach(['unite' => 'Unité', 'heure' => 'Heure', 'jour' => 'Jour', 'mois' => 'Mois', 'forfait' => 'Forfait'] as $valeur => $libelle)
                <option value="{{ $valeur }}" @selected(old('unite', $element->unite ?? 'forfait') === $valeur)>{{ $libelle }}</option>
            @endforeach
        </select>
        @error('unite')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-prix">Prix unitaire HT (MGA) *</label>
        <input id="c021-prix" name="prix_ht" inputmode="decimal" maxlength="16" placeholder="125000.00" value="{{ old('prix_ht', $element->prix_ht ?? '0.00') }}" required>
        @error('prix_ht')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-tva">TVA — taux décimal *</label>
        <input id="c021-tva" name="tva_taux" inputmode="decimal" maxlength="6" value="{{ old('tva_taux', $element->tva_taux ?? $tvaDefaut ?? '0.0000') }}" required>
        <span class="c021-help">Ex. 0.2000 = 20 %. Vérifier le taux applicable.</span>
        @error('tva_taux')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field c021-wide"><label for="c021-description">Description interne</label>
        <textarea id="c021-description" name="description" maxlength="2000" rows="3">{{ old('description', $element->description ?? '') }}</textarea>
        @error('description')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
</div>
<p class="c021-help">Le tarif est indicatif : aucune facture ni échéance n'est créée automatiquement. Un produit est ponctuel dans cette version.</p>
