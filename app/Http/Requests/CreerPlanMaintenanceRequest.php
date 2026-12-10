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

final class CreerPlanMaintenanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('create', TicketService::class);
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'site_client_id' => ['required', 'integer', Rule::exists('sites_clients', 'id')->where('societe_id', $societe)],
            'contrat_id' => ['nullable', 'integer', Rule::exists('contrats_clients', 'id')->where('societe_id', $societe)],
            'objet' => ['required', 'string', 'max:200'],
            'periodicite' => ['required', Rule::in(['mensuel', 'trimestriel', 'semestriel', 'annuel'])],
            'prochaine_visite' => ['required', 'date_format:Y-m-d'],
            'observations' => ['nullable', 'string', 'max:3000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->has('client_id')) {
                return;
            }
            $societe = SocieteActive::id($this->user());
            foreach (['site_client_id' => 'sites_clients', 'contrat_id' => 'contrats_clients'] as $champ => $table) {
                $id = $this->input($champ);
                if ($id === null || $id === '' || $validator->errors()->has($champ)) {
                    continue;
                }
                if (!DB::table($table)->where('societe_id', $societe)->where('client_id', $this->input('client_id'))
                    ->where('id', $id)->exists()) {
                    $validator->errors()->add($champ, 'Le site ou contrat doit appartenir au client et à la société.');
                }
            }
        });
    }
}
