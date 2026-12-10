<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\RefacturationInterne023;
use App\Support\AccesRefacturation023;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreerRefacturationInterne023Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesRefacturation023::administrer($this->user());
    }

    public function rules(): array
    {
        return [
            'societe_emettrice_id' => ['required', 'integer', Rule::exists('societes', 'id')],
            'societe_beneficiaire_id' => ['required', 'integer', 'different:societe_emettrice_id', Rule::exists('societes', 'id')],
            'date_refacturation' => ['required', 'date_format:Y-m-d'],
            'categorie' => ['required', Rule::in(array_keys(RefacturationInterne023::CATEGORIES))],
            'libelle' => ['required', 'string', 'min:3', 'max:200'],
            'montant' => ['required', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'societe_beneficiaire_id.different' => 'La société émettrice et la bénéficiaire doivent être différentes.',
            'montant.regex' => 'Montant hors taxe positif, avec un point décimal et 2 décimales maximum.',
        ];
    }
}
