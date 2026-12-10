<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\RelancesDevis027;
use App\Support\AccesDevis025;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RelancerDevis027Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesDevis025::ecrire($this->user());
    }

    public function rules(): array
    {
        return [
            'date_relance' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'canal' => ['required', Rule::in(array_keys(RelancesDevis027::CANAUX))],
            'note' => ['required', 'string', 'min:3', 'max:500'],
            'prochaine_relance' => ['nullable', 'date_format:Y-m-d', 'after:date_relance'],
        ];
    }

    public function messages(): array
    {
        return [
            'date_relance.before_or_equal' => 'La date de relance ne peut pas être dans le futur.',
            'note.min' => 'Note obligatoire : ce qui a été dit ou convenu.',
            'prochaine_relance.after' => 'La prochaine relance doit suivre la relance.',
        ];
    }
}
