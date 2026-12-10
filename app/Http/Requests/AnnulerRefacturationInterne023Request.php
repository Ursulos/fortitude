<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesRefacturation023;
use Illuminate\Foundation\Http\FormRequest;

final class AnnulerRefacturationInterne023Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesRefacturation023::administrer($this->user());
    }

    public function rules(): array
    {
        return ['motif' => ['required', 'string', 'min:5', 'max:200']];
    }
}
