<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\ParcEquipements028;
use App\Support\AccesOperations;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class EnregistrerEquipement028Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesOperations::ecrire($this->user());
    }

    public function rules(): array
    {
        $s = SocieteActive::id($this->user());
        return [
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->where('societe_id', $s)],
            'site_client_id' => ['nullable', 'integer', Rule::exists('sites_clients', 'id')->where('societe_id', $s)],
            'contrat_id' => ['nullable', 'integer', Rule::exists('contrats_clients', 'id')->where('societe_id', $s)],
            'article_id' => ['nullable', 'integer', Rule::exists('articles', 'id')->where('societe_id', $s)],
            'designation' => ['nullable', 'string', 'max:200'],
            'categorie' => ['required', Rule::in(array_keys(ParcEquipements028::CATEGORIES))],
            'marque_modele' => ['nullable', 'string', 'max:150'],
            'numero_serie' => ['nullable', 'string', 'max:80'],
            'emplacement' => ['nullable', 'string', 'max:150'],
            'date_installation' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'garantie_jusqu_au' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_installation'],
        ];
    }
}
