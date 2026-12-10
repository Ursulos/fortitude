<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\RecouvrementDossier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class EnregistrerDossierRecouvrementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', RecouvrementDossier::class);
    }

    protected function prepareForValidation(): void
    {
        foreach (['statut_dossier', 'promesse_montant', 'observations'] as $champ) {
            if (is_string($this->input($champ))) {
                $this->merge([$champ => trim($this->input($champ))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'statut_dossier' => ['required', Rule::in(['ouvert', 'en_suivi', 'promesse', 'clos'])],
            'promesse_date' => ['nullable', 'date_format:Y-m-d', 'required_with:promesse_montant'],
            'promesse_montant' => [
                'nullable', 'required_with:promesse_date',
                'regex:/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/', 'gt:0',
            ],
            'prochaine_relance' => ['nullable', 'date_format:Y-m-d'],
            'observations' => ['nullable', 'string', 'max:10000'],
        ];
    }
}
