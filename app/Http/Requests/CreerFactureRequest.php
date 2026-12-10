<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Facture;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class CreerFactureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Facture::class);
    }

    protected function prepareForValidation(): void
    {
        $champs = [];
        foreach (['numero', 'type_service', 'periode_facturee', 'montant_ht', 'tva', 'observations'] as $nom) {
            if (is_string($this->input($nom))) {
                $champs[$nom] = trim($this->input($nom));
            }
        }
        $this->merge($champs);
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'numero' => ['required', 'string', 'max:50', Rule::unique('factures', 'numero')->where('societe_id', $societe)],
            'date_facture' => ['required', 'date_format:Y-m-d'],
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'type_service' => ['nullable', 'string', 'max:100'],
            'periode_facturee' => ['nullable', 'string', 'max:60'],
            'montant_ht' => ['required', 'regex:/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/', 'gt:0'],
            'tva' => ['nullable', 'regex:/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/'],
            'delai_jours' => ['nullable', 'integer', 'between:0,3650'],
            'origine' => ['required', Rule::in(['facture', 'reprise_solde'])],
            'observations' => ['nullable', 'string', 'max:10000'],
        ];
    }
}
