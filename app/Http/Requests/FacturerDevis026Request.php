<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesComptable;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class FacturerDevis026Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesComptable::ecrire($this->user());
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'numero' => ['required', 'string', 'max:50', Rule::unique('factures', 'numero')->where('societe_id', $societe)],
            'date_facture' => ['required', 'date_format:Y-m-d'],
            'delai_jours' => ['nullable', 'integer', 'between:0,3650'],
            'mode' => ['nullable', Rule::in(['solde', 'pourcentage', 'montant'])],
            'pourcentage' => ['nullable', 'required_if:mode,pourcentage', 'regex:/^\d{1,2}([.,]\d{1,2})?$/'],
            'montant' => ['nullable', 'required_if:mode,montant', 'regex:/^\d{1,13}([.,]\d{1,2})?$/'],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'creer_client' => ['nullable', 'boolean'],
            'client_code' => ['nullable', 'string', 'max:20'],
            'client_nom' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return [
            'numero.unique' => 'Ce numéro de facture existe déjà.',
            'pourcentage.required_if' => 'Indiquez le pourcentage de l’acompte.',
            'pourcentage.regex' => 'Pourcentage invalide (2 décimales maximum).',
            'montant.required_if' => 'Indiquez le montant HT de la tranche.',
            'montant.regex' => 'Montant invalide (2 décimales maximum).',
        ];
    }
}
