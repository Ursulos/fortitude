<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesComptable;
use Illuminate\Foundation\Http\FormRequest;

final class ConfirmerEcrituresRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && AccesComptable::ecrire($this->user());
    }

    /** @return array<string,list<string>> */
    public function rules(): array
    {
        return [
            'jeton' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'confirmation' => ['required', 'accepted'],
        ];
    }
}
