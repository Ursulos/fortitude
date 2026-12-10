<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Reclamation;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class CreerReclamationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', Reclamation::class);
    }

    protected function prepareForValidation(): void
    {
        $donnees = [];
        foreach (['facture_numero', 'motif', 'observations'] as $champ) {
            if (is_string($this->input($champ))) {
                $donnees[$champ] = trim($this->input($champ));
            }
        }
        $this->merge($donnees);
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());

        return [
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')
                ->where('societe_id', $societe)],
            'date_reclamation' => ['required', 'date_format:Y-m-d'],
            'facture_numero' => ['nullable', 'string', 'max:50'],
            'motif' => ['required', 'string', 'max:200'],
            'observations' => ['nullable', 'string', 'max:10000'],
        ];
    }
}
