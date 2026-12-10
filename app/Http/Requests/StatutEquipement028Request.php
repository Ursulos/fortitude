<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\ParcEquipements028;
use App\Support\AccesOperations;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StatutEquipement028Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesOperations::ecrire($this->user());
    }

    public function rules(): array
    {
        return ['statut' => ['required', Rule::in(array_keys(ParcEquipements028::STATUTS))], 'note' => ['nullable', 'string', 'max:300']];
    }
}
