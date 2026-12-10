<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\MaintenancePreventive028;
use App\Support\AccesOperations;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ModifierPlanMaintenance028Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesOperations::ecrire($this->user());
    }

    public function rules(): array
    {
        $s = SocieteActive::id($this->user());
        return [
            'objet' => ['required', 'string', 'max:200'],
            'periodicite' => ['required', Rule::in(array_keys(MaintenancePreventive028::PAS_MOIS))],
            'prochaine_visite' => ['required', 'date_format:Y-m-d'],
            'preavis_jours' => ['required', 'integer', 'between:0,90'],
            'duree_visite_min' => ['required', 'integer', 'between:15,720'],
            'technicien_defaut_id' => ['nullable', 'integer', Rule::exists('user_societes', 'user_id')->where('societe_id', $s)],
            'observations' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
