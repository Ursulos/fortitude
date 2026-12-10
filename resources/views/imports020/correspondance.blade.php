@extends('layouts.app')
@section('content')
<section class="import020">
    <div class="page-heading"><div><p class="import020-eyebrow">Imports · Étape 2/4</p><h1>Correspondance des colonnes</h1><p class="muted">Type : {{ ucfirst($attente['type']) }}. Choisissez la colonne d'origine pour chaque champ.</p></div></div>
    @if($errors->any())<div class="field-error" role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
    <section class="import020-panel">
        <form method="post" action="{{ route('imports020.preparer') }}">@csrf
            <div class="import020-mapping">
                @foreach($colonnes as $champ)
                <div class="import020-maprow">
                    <label for="map_{{ $champ }}">{{ str_replace('_', ' ', ucfirst($champ)) }} @if(in_array($champ, $obligatoires, true))<span class="import020-required">obligatoire</span>@endif</label>
                    <select id="map_{{ $champ }}" name="mapping[{{ $champ }}]" @if(in_array($champ, $obligatoires, true)) required @endif>
                        <option value="">Non renseigné</option>
                        @foreach($entetes as $entete)
                            <option value="{{ $entete }}" @selected(old('mapping.'.$champ, mb_strtolower($entete) === mb_strtolower($champ) ? $entete : '') === $entete)>{{ $entete }}</option>
                        @endforeach
                    </select>
                </div>
                @endforeach
            </div>
            <div class="import020-actions"><button type="submit" class="btn btn-primary">Contrôler les données</button><a href="{{ route('imports020.index') }}">Retour au centre</a></div>
        </form>
    </section>
</section>
@endsection
