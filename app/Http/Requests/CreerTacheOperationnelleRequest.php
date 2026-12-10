<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\TacheOperationnelle;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class CreerTacheOperationnelleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', TacheOperationnelle::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'titre' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'responsable_user_id' => ['required', 'integer', Rule::exists('users', 'id')->where('actif', 1)],
            'priorite' => ['required', Rule::in(['normale', 'haute', 'urgente'])],
            'echeance_le' => ['required', 'date_format:Y-m-d'],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'ticket_id' => ['nullable', 'integer', Rule::exists('tickets_services', 'id')->where('societe_id', $societe)],
            'contrat_id' => ['nullable', 'integer', Rule::exists('contrats_clients', 'id')->where('societe_id', $societe)],
        ];
    }
}
