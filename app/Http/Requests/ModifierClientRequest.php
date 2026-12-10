<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Client;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class ModifierClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        $client = $this->route('client');
        return $client instanceof Client && Gate::allows('update', $client);
    }

    protected function prepareForValidation(): void
    {
        $nettoyes = [];
        foreach (['code', 'nom'] as $champ) {
            if (is_string($this->input($champ))) {
                $nettoyes[$champ] = trim($this->input($champ));
            }
        }
        $this->merge($nettoyes);
    }

    public function rules(): array
    {
        /** @var Client $client */
        $client = $this->route('client');
        $societeId = SocieteActive::id($this->user());

        return [
            'code' => ['required', 'string', 'max:20', Rule::unique('clients', 'code')->where('societe_id', $societeId)->ignore($client->id)],
            'nom' => ['required', 'string', 'max:200'],
            'agence_id' => ['nullable', 'integer', Rule::exists('agences', 'id')->where('societe_id', $societeId)],
            'telephone' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:150'],
            'observations' => ['nullable', 'string', 'max:10000'],
            'actif' => ['required', 'boolean'],
        ];
    }
}
