<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Encaissement;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class CreerEncaissementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Encaissement::class);
    }

    protected function prepareForValidation(): void
    {
        $champs = [];
        foreach (['numero_facture', 'mode_paiement', 'reference', 'montant', 'observations'] as $nom) {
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
            'date_encaissement' => ['required', 'date_format:Y-m-d'],
            'numero_facture' => ['nullable', 'string', 'max:50'],
            'mode_paiement' => ['nullable', 'string', 'max:60'],
            'compte_id' => ['nullable', 'integer', Rule::exists('comptes', 'id')->where('societe_id', $societe)],
            'reference' => ['nullable', 'string', 'max:100'],
            'montant' => ['required', 'regex:/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/', 'gt:0'],
            'statut' => ['required', Rule::in(['recu_non_depose', 'depose', 'credite', 'rejete'])],
            'observations' => ['nullable', 'string', 'max:10000'],
        ];
    }
}
