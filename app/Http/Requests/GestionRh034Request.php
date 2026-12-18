<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesRh034;
use Illuminate\Foundation\Http\FormRequest;

/** Dossiers et demandes de congé : direction et juridique (RH). Le contrôle de fond est fait par les services. */
final class GestionRh034Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesRh034::gerer($this->user());
    }

    public function rules(): array
    {
        return [];
    }
}
