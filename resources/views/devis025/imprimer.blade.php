<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Devis {{ $devis->numero }}</title>
<style>
    body{font-family:Arial,Helvetica,sans-serif;color:#1c2733;margin:0;padding:28px;font-size:13px;line-height:1.45}
    .tete{display:flex;justify-content:space-between;gap:20px;border-bottom:2px solid #243e61;padding-bottom:12px;margin-bottom:18px}
    h1{margin:0;font-size:22px;color:#243e61}
    table{width:100%;border-collapse:collapse;margin-top:12px}
    th,td{border:1px solid #ccd3da;padding:7px 8px;text-align:left;vertical-align:top}
    th{background:#eef2f6;font-size:12px}
    td.n,th.n{text-align:right;white-space:nowrap}
    .totaux{margin-left:auto;width:320px}
    .totaux td{border:none;border-bottom:1px solid #e2e6ea}
    .fort td{font-weight:700;font-size:15px;border-top:2px solid #243e61}
    .zone{display:flex;gap:20px;margin-top:26px}
    .zone>div{flex:1;border:1px solid #ccd3da;padding:10px;min-height:90px}
    .statut{display:inline-block;border:1px solid #9aa7b4;padding:2px 8px;border-radius:4px;font-size:12px}
    .pre{white-space:pre-wrap}
    .actions{margin-bottom:16px}
    button{padding:8px 14px;border:1px solid #243e61;background:#243e61;color:#fff;border-radius:5px;cursor:pointer}
    @media print{.actions{display:none}body{padding:0}}
</style>
</head>
<body>
<div class="actions"><button type="button" onclick="window.print()">Imprimer / enregistrer en PDF</button></div>
<div class="tete">
    <div><h1>DEVIS {{ $devis->numero }}</h1><div>@if($devis->revision > 1)Révision {{ $devis->revision }} — @endif<span class="statut">{{ \App\Models\DevisCommercial025::LIBELLES[$statutEffectif] ?? $statutEffectif }}</span></div></div>
    <div style="text-align:right"><strong>{{ $societeNom }}</strong><br>Date : {{ $devis->date_devis }}<br>Valable jusqu’au : {{ $devis->date_validite }}</div>
</div>
<p><strong>Destinataire :</strong> {{ $destinataire?->nom ?? '—' }}@if($contactNom) — à l’attention de {{ $contactNom }}@endif
@if($destinataire?->telephone)<br>Tél. : {{ $destinataire->telephone }}@endif @if($destinataire?->email)<br>E-mail : {{ $destinataire->email }}@endif</p>
<p><strong>Objet :</strong> {{ $devis->objet }}</p>
<table>
    <thead><tr><th>#</th><th>Désignation</th><th>Fréquence</th><th class="n">Qté</th><th class="n">Prix unitaire HT</th><th class="n">Remise</th><th class="n">TVA</th><th class="n">Total HT</th></tr></thead>
    <tbody>
    @foreach($lignes as $l)
        <tr><td>{{ $l['ordre'] }}</td><td>{{ $l['designation'] }}</td><td>{{ $l['frequence'] }}</td><td class="n">{{ $l['quantite'] }}</td>
            <td class="n">{{ \App\Support\Montant::afficher($l['prix_unitaire_ht']) }}</td><td class="n">{{ $l['remise_pourcent'] }} %</td>
            <td class="n">{{ rtrim(rtrim(number_format((float) $l['tva_taux'] * 100, 2, '.', ''), '0'), '.') }} %</td>
            <td class="n">{{ \App\Support\Montant::afficher($l['total_ht']) }}</td></tr>
    @endforeach
    </tbody>
</table>
<table class="totaux">
    <tr><td>Total HT</td><td class="n">{{ \App\Support\Montant::afficher($devis->total_ht) }}</td></tr>
    <tr><td>TVA</td><td class="n">{{ \App\Support\Montant::afficher($devis->total_tva) }}</td></tr>
    <tr class="fort"><td>Total TTC</td><td class="n">{{ \App\Support\Montant::afficher($devis->total_ttc) }}</td></tr>
</table>
@if($devis->conditions)<p><strong>Conditions</strong></p><p class="pre">{{ $devis->conditions }}</p>@endif
<div class="zone">
    <div><strong>Pour {{ $societeNom }}</strong><br>Nom, date et signature :</div>
    <div><strong>Bon pour accord — le client</strong><br>Nom, date, cachet et signature :</div>
</div>
</body>
</html>
