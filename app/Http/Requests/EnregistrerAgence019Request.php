<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesAgences019;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class EnregistrerAgence019Request extends FormRequest
{
    public function authorize(): bool
    {
        if (! AccesAgences019::administrer($this->user())) {
            return false;
        }
        $id = $this->route('agence');
        return $id === null || DB::table('agences')
            ->where('societe_id', SocieteActive::id($this->user()))
            ->where('id', (int) $id)->exists();
    }

    protected function prepareForValidation(): void
    {
        $donnees = [];
        if (is_string($this->input('code'))) {
            $donnees['code'] = strtoupper(trim($this->input('code')));
        }
        if (is_string($this->input('nom'))) {
            $donnees['nom'] = trim($this->input('nom'));
        }
        $this->merge($donnees);
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        $identifiant = (int) ($this->route('agence') ?? 0);
        return [
            'code' => ['required', 'string', 'max:10', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/',
                Rule::unique('agences', 'code')->where('societe_id', $societe)->ignore($identifiant)],
            'nom' => ['required', 'string', 'max:100'],
            'actif' => ['required', 'boolean'],
        ];
    }
}
