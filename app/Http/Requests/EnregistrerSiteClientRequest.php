<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class EnregistrerSiteClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        $client = $this->route('client');
        return $client instanceof Client && Gate::allows('update', $client);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $client = $this->route('client');
        $site = $this->route('site');
        $unique = Rule::unique('sites_clients', 'code')
            ->where('societe_id', $client instanceof Client ? $client->societe_id : 0);
        if (is_numeric($site)) {
            $unique->ignore((int) $site);
        }
        return [
            'code' => ['required', 'string', 'max:40', $unique],
            'nom' => ['required', 'string', 'max:150'],
            'adresse' => ['nullable', 'string', 'max:250'],
            'commune' => ['nullable', 'string', 'max:100'],
            'ville' => ['nullable', 'string', 'max:100'],
            'consignes_non_sensibles' => ['nullable', 'string', 'max:2000'],
            'actif' => ['required', 'boolean'],
        ];
    }
}
