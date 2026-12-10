<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesComptable;
use Illuminate\Foundation\Http\FormRequest;

final class PrevisualiserEcrituresRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && AccesComptable::ecrire($this->user());
    }

    /** @return array<string,list<string>> */
    public function rules(): array
    {
        return [
            'type' => ['required', 'in:factures,encaissements,avoirs'],
            'fichier' => ['required', 'file', 'max:2048', 'extensions:csv', 'mimes:csv,txt'],
        ];
    }
}
