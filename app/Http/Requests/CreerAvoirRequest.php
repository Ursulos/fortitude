<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Avoir;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class CreerAvoirRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Avoir::class);
    }

    protected function prepareForValidation(): void
    {
        $champs = [];
        foreach (['numero', 'facture_numero', 'montant', 'motif', 'observations'] as $nom) {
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
            'numero' => ['required', 'string', 'max:50', Rule::unique('avoirs', 'numero')->where('societe_id', $societe)],
            'date_avoir' => ['required', 'date_format:Y-m-d'],
            'facture_numero' => ['nullable', 'string', 'max:50', Rule::exists('factures', 'numero')->where('societe_id', $societe)],
            'client_id' => ['required_without:facture_numero', 'nullable', 'integer',
                Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'montant' => ['required', 'regex:/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/', 'gt:0'],
            'motif' => ['nullable', 'string', 'max:150'],
            'observations' => ['nullable', 'string', 'max:10000'],
        ];
    }
}
