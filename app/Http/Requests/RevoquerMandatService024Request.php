<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesMandats024;
use Illuminate\Foundation\Http\FormRequest;

final class RevoquerMandatService024Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesMandats024::administrer($this->user());
    }

    public function rules(): array
    {
        return ['motif' => ['required', 'string', 'min:5', 'max:200']];
    }
}
