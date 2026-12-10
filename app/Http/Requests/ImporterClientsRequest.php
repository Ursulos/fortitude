<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class ImporterClientsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('import', Client::class);
    }

    public function rules(): array
    {
        return [
            'fichier' => ['required', 'file', 'max:2048', 'mimes:csv,txt'],
        ];
    }
}
