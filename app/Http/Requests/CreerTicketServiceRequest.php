<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\TicketService;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class CreerTicketServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', TicketService::class);
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'reference' => ['required', 'string', 'max:60', Rule::unique('tickets_services', 'reference')->where('societe_id', $societe)],
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'site_client_id' => ['nullable', 'integer', Rule::exists('sites_clients', 'id')->where('societe_id', $societe)],
            'contrat_id' => ['nullable', 'integer', Rule::exists('contrats_clients', 'id')->where('societe_id', $societe)],
            'reclamation_id' => ['nullable', 'integer', Rule::exists('reclamations', 'id')->where('societe_id', $societe)],
            'type' => ['required', Rule::in(['installation', 'panne', 'maintenance', 'controle', 'autre'])],
            'priorite' => ['required', Rule::in(['normale', 'haute', 'urgente'])],
            'objet' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:5000'],
            'date_demande' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('client_id')) {
                return;
            }
            $societe = SocieteActive::id($this->user());
            $client = $this->input('client_id');
            foreach (['site_client_id' => 'sites_clients', 'contrat_id' => 'contrats_clients',
                'reclamation_id' => 'reclamations'] as $champ => $table) {
                $id = $this->input($champ);
                if ($id === null || $id === '' || $validator->errors()->has($champ)) {
                    continue;
                }
                if (!DB::table($table)->where('societe_id', $societe)->where('client_id', $client)
                    ->where('id', $id)->exists()) {
                    $validator->errors()->add($champ, 'La référence doit appartenir au client et à la société sélectionnés.');
                }
            }
        });
    }
}
