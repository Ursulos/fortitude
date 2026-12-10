<?php
declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class RecupererMfaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return ['code_secours' => ['required', 'string', 'max:60', 'regex:/^[A-Fa-f0-9-]{19,60}$/D']];
    }
}
