<tr>
    <td><select name="lignes[{{ $i }}][catalogue_reference_id]" data-champ="catalogue" aria-label="Référence du catalogue">
        <option value="">—</option>
        @foreach($catalogue as $c)<option value="{{ $c->id }}" data-nom="{{ $c->nom }}" data-frequence="{{ $c->frequence }}" data-prix="{{ $c->prix_ht }}" data-tva="{{ rtrim(rtrim(number_format((float) $c->tva_taux * 100, 2, '.', ''), '0'), '.') }}" @selected((int) ($l['catalogue_reference_id'] ?? 0) === (int) $c->id)>{{ $c->code }} — {{ $c->nom }}</option>@endforeach
    </select></td>
    <td><input type="text" name="lignes[{{ $i }}][designation]" data-champ="designation" maxlength="200" value="{{ $l['designation'] ?? '' }}" aria-label="Désignation"></td>
    <td><select name="lignes[{{ $i }}][frequence]" data-champ="frequence" aria-label="Fréquence">
        @foreach($frequences as $f)<option value="{{ $f }}" @selected(($l['frequence'] ?? 'ponctuel') === $f)>{{ $f }}</option>@endforeach
    </select></td>
    <td><input type="text" inputmode="decimal" name="lignes[{{ $i }}][quantite]" data-champ="quantite" value="{{ $l['quantite'] ?? '1' }}" aria-label="Quantité" size="6"></td>
    <td><input type="text" inputmode="decimal" name="lignes[{{ $i }}][prix_unitaire_ht]" data-champ="prix" value="{{ $l['prix_unitaire_ht'] ?? '' }}" aria-label="Prix unitaire HT" size="12"></td>
    <td><input type="text" inputmode="decimal" name="lignes[{{ $i }}][remise_pourcent]" data-champ="remise" value="{{ $l['remise_pourcent'] ?? '0' }}" aria-label="Remise en pourcentage" size="5"></td>
    <td><input type="text" inputmode="decimal" name="lignes[{{ $i }}][tva_pourcent]" data-champ="tva" value="{{ $l['tva_pourcent'] ?? '20' }}" aria-label="TVA en pourcentage" size="5"></td>
    <td data-champ="total">0</td>
    <td><button type="button" data-supprimer aria-label="Supprimer la ligne">×</button></td>
</tr>
