<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\RecouvrementDossier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class EnregistrerActionRecouvrementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', RecouvrementDossier::class);
    }

    protected function prepareForValidation(): void
    {
        foreach (['canal', 'commentaire'] as $champ) {
            if (is_string($this->input($champ))) {
                $this->merge([$champ => trim($this->input($champ))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'date_action' => ['required', 'date_format:Y-m-d'],
            'canal' => ['nullable', Rule::in(['telephone', 'whatsapp', 'email', 'visite', 'courrier', 'autre'])],
            'commentaire' => ['required', 'string', 'min:3', 'max:10000'],
        ];
    }
}
