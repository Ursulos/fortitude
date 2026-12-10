<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesMandats024;
use App\Support\CatalogueServices024;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreerMandatService024Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesMandats024::administrer($this->user());
    }

    public function rules(): array
    {
        return [
            'societe_prestataire_id' => ['required', 'integer', Rule::exists('societes', 'id')],
            'societe_cliente_id' => ['required', 'integer', 'different:societe_prestataire_id', Rule::exists('societes', 'id')],
            'service' => ['required', Rule::in(array_keys(CatalogueServices024::SERVICES))],
        ];
    }

    public function messages(): array
    {
        return ['societe_cliente_id.different' => 'La société prestataire et la cliente doivent être différentes.'];
    }
}
