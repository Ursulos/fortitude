<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\FactureFournisseur;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class CreerFactureFournisseurRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', FactureFournisseur::class);
    }

    protected function prepareForValidation(): void
    {
        $donnees = [];
        foreach (['reference', 'fournisseur', 'categorie', 'montant_ttc', 'observations'] as $cle) {
            if (is_string($this->input($cle))) {
                $donnees[$cle] = trim($this->input($cle));
            }
        }
        $this->merge($donnees);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'reference' => ['required', 'string', 'max:60'],
            'fournisseur' => ['required', 'string', 'max:150'],
            'categorie' => ['nullable', 'string', 'max:100'],
            'agence_id' => ['nullable', 'integer', Rule::exists('agences', 'id')->where('societe_id', $societe)],
            'date_facture' => ['required', 'date_format:Y-m-d'],
            'delai_jours' => ['nullable', 'integer', 'between:0,3650'],
            'montant_ttc' => ['required', 'regex:/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/', 'gt:0'],
            'observations' => ['nullable', 'string', 'max:10000'],
        ];
    }
}
