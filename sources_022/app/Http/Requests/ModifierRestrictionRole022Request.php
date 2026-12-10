<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\ModulesSocietes022;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ModifierRestrictionRole022Request extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->actif && $this->user()?->acces_groupe === 'complet';
    }

    public function rules(): array
    {
        return [
            'societe_id' => ['required', 'integer', Rule::exists('societes', 'id')],
            'module' => ['required', Rule::in(array_keys(ModulesSocietes022::MODULES))],
            'role' => ['required', Rule::in(ModulesSocietes022::ROLES)],
            'restriction' => ['required', Rule::in(['heritage','lecture','bloque'])],
        ];
    }
}
