<?php
declare(strict_types=1);
namespace App\Http\Requests;
use App\Models\ContratClient;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
final class CreerContratRequest extends FormRequest
{
    public function authorize(): bool { return Gate::allows('create', ContratClient::class); }
    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'reference' => ['required', 'string', 'max:60', Rule::unique('contrats_clients', 'reference')->where('societe_id', $societe)],
            'objet' => ['required', 'string', 'max:200'],
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'site_client_id' => ['nullable', 'integer', Rule::exists('sites_clients', 'id')->where('societe_id', $societe)],
            'proforma_id' => ['nullable', 'integer', Rule::exists('proformas', 'id')->where('societe_id', $societe)],
            'opportunite_id' => ['nullable', 'integer', Rule::exists('opportunites', 'id')->where('societe_id', $societe)],
            'date_debut' => ['required', 'date_format:Y-m-d'],
            'date_fin' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_debut'],
            'periodicite' => ['required', Rule::in(['mensuel', 'trimestriel', 'semestriel', 'annuel'])],
            'montant_ht_previsionnel' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999.99'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $societe = SocieteActive::id($this->user());
            $client = $this->input('client_id');
            if ($validator->errors()->has('client_id')) { return; }
            foreach (['site_client_id' => 'sites_clients', 'proforma_id' => 'proformas'] as $champ => $table) {
                $id = $this->input($champ);
                if ($id === null || $id === '' || $validator->errors()->has($champ)) { continue; }
                if (!DB::table($table)->where('societe_id', $societe)->where('id', $id)
                    ->where('client_id', $client)->exists()) {
                    $validator->errors()->add($champ, 'Cette pièce ou ce site ne correspond pas au client sélectionné.');
                }
            }
            $opp = $this->input('opportunite_id');
            if ($opp !== null && $opp !== '' && !$validator->errors()->has('opportunite_id')) {
                $info = DB::table('opportunites')->where('societe_id', $societe)->where('id', $opp)->first(['prospect_id', 'proforma_id']);
                if ($info !== null) {
                    $prospect = DB::table('prospects')->where('societe_id', $societe)->where('id', $info->prospect_id)
                        ->first(['client_id']);
                    if ($prospect !== null && $prospect->client_id !== null && (int)$prospect->client_id !== (int)$client) {
                        $validator->errors()->add('opportunite_id', 'Cette opportunité est rattachée à un autre client.');
                    }
                    $proforma = $this->input('proforma_id');
                    if ($proforma !== null && $proforma !== '' && $info->proforma_id !== null
                        && (int)$info->proforma_id !== (int)$proforma) {
                        $validator->errors()->add('proforma_id', 'La proforma ne correspond pas à celle de cette opportunité.');
                    }
                }
            }
        });
    }
}
