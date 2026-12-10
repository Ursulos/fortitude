<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class EnregistrerContactClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        $client = $this->route('client');
        return $client instanceof Client && Gate::allows('update', $client);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'nom' => ['required', 'string', 'max:150'],
            'fonction' => ['nullable', 'string', 'max:100'],
            'telephone' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email:rfc', 'max:150'],
            'type_contact' => ['nullable', Rule::in(['decisionnaire', 'administratif', 'technique', 'facturation', 'autre'])],
            'canal_prefere' => ['nullable', Rule::in(['telephone', 'email', 'visite', 'aucun'])],
            'contact_autorise' => ['nullable', 'boolean'],
            'consentement_source' => ['nullable', 'string', 'max:120'],
            'consentement_date' => ['nullable', 'date'],
            'est_principal' => ['required', 'boolean'],
            'actif' => ['required', 'boolean'],
        ];
    }
}
