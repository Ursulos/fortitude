<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesGardiennage030;
use Illuminate\Foundation\Http\FormRequest;

/** Planning et pointage : direction et stock. Le contrôle de fond (dates, habilitation, chevauchements) est fait par le service. */
final class PlanificationGarde030Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesGardiennage030::planifier($this->user());
    }

    public function rules(): array
    {
        return [];
    }
}
