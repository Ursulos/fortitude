<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesDevis025;
use Illuminate\Foundation\Http\FormRequest;

final class AccepterDevis025Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesDevis025::ecrire($this->user());
    }

    public function rules(): array
    {
        return [
            'date_decision' => ['required', 'date_format:Y-m-d'],
            'signataire_client' => ['required', 'string', 'min:2', 'max:150'],
            'reference_bon_commande' => ['nullable', 'string', 'max:60'],
        ];
    }
}
