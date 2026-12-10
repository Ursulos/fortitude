<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesOperations;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ReinstallerEquipement028Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesOperations::ecrire($this->user());
    }

    public function rules(): array
    {
        $s = SocieteActive::id($this->user());
        return [
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('societe_id', $s)],
            'site_client_id' => ['nullable', 'integer', Rule::exists('sites_clients', 'id')->where('societe_id', $s)],
            'contrat_id' => ['nullable', 'integer', Rule::exists('contrats_clients', 'id')->where('societe_id', $s)],
            'emplacement' => ['nullable', 'string', 'max:150'],
            'date_installation' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }
}
