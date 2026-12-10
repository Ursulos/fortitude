<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Reclamation;
use App\Support\StatutsReclamation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class AjouterEchangeReclamationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $reclamation = $this->route('reclamation');

        return $reclamation instanceof Reclamation
            && Gate::allows('ajouterEchange', $reclamation);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('contenu'))) {
            $this->merge(['contenu' => trim($this->input('contenu'))]);
        }
    }

    public function rules(): array
    {
        return [
            'date_echange' => ['required', 'date_format:Y-m-d\TH:i'],
            'type_echange' => ['required', 'string', Rule::in(array_keys(StatutsReclamation::TYPES_ECHANGE))],
            'contenu' => ['required', 'string', 'max:10000'],
        ];
    }
}
