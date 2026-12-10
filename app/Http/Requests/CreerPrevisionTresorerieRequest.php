<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\PrevisionTresorerie;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class CreerPrevisionTresorerieRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', PrevisionTresorerie::class);
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'reference' => ['required', 'string', 'max:60',
                Rule::unique('previsions_tresorerie', 'reference')->where('societe_id', $societe)],
            'libelle' => ['required', 'string', 'max:200'],
            'sens' => ['required', Rule::in(['entree', 'sortie'])],
            'date_prevue' => ['required', 'date_format:Y-m-d'],
            'montant_previsionnel' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999.99'],
            'fiabilite' => ['required', Rule::in(['confirmee', 'probable', 'incertaine'])],
            'observations' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
