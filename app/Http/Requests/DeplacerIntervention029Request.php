<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesOperations;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DeplacerIntervention029Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesOperations::ecrire($this->user());
    }

    public function rules(): array
    {
        $s = SocieteActive::id($this->user());
        return [
            'date_prevue' => ['required', 'date_format:Y-m-d\TH:i'],
            'technicien_id' => ['nullable', 'integer', Rule::exists('user_societes', 'user_id')->where('societe_id', $s)],
            'duree_prevue_min' => ['required', 'integer', 'between:15,720'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
