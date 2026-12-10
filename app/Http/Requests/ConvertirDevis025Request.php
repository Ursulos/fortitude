<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesDevis025;
use App\Support\CalculDevis025;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ConvertirDevis025Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesDevis025::ecrire($this->user());
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'periodicite' => ['nullable', Rule::in(array_keys(CalculDevis025::PERIODICITES))],
            'date_debut' => ['required', 'date_format:Y-m-d'],
            'date_fin' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_debut'],
            'reference' => ['nullable', 'string', 'max:60'],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'creer_client' => ['nullable', 'boolean'],
            'client_code' => ['nullable', 'string', 'max:20'],
            'client_nom' => ['nullable', 'string', 'max:200'],
        ];
    }
}
