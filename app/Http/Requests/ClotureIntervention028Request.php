<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesOperations;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ClotureIntervention028Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesOperations::ecrire($this->user());
    }

    /** Les contrôles de fond (appartenance au client, stock, séries) sont faits par le service, dans la transaction. */
    public function rules(): array
    {
        return [
            'date_realisation' => ['required', 'date_format:Y-m-d\TH:i'],
            'compte_rendu' => ['required', 'string', 'min:3', 'max:5000'],
            'resultat' => ['required', Rule::in(['resolu', 'a_suivre'])],
            'heure_arrivee' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'heure_depart' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'signataire_client' => ['nullable', 'string', 'max:150'],
            'equipements' => ['nullable', 'array', 'max:100'],
            'materiel' => ['nullable', 'array', 'max:50'],
        ];
    }
}
