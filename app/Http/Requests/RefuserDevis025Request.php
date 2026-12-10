<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesDevis025;
use Illuminate\Foundation\Http\FormRequest;

final class RefuserDevis025Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesDevis025::ecrire($this->user());
    }

    public function rules(): array
    {
        return ['motif' => ['required', 'string', 'min:5', 'max:200'], 'opportunite_perdue' => ['nullable', 'boolean']];
    }
}
