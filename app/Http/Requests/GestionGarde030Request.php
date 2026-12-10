<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesGardiennage030;
use Illuminate\Foundation\Http\FormRequest;

/** Agents et postes de garde : réservé à la direction. Le contrôle de fond (champs, appartenance, unicité) est fait par les services. */
final class GestionGarde030Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesGardiennage030::gerer($this->user());
    }

    public function rules(): array
    {
        return [];
    }
}
