<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesMandats024;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DefinirAppartenance024Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesMandats024::administrer($this->user());
    }

    public function rules(): array
    {
        return ['societe_id' => ['nullable', 'integer', Rule::exists('societes', 'id')]];
    }
}
