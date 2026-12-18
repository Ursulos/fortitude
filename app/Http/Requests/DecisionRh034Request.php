<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesRh034;
use Illuminate\Foundation\Http\FormRequest;

/** Décision sur un congé : direction uniquement. */
final class DecisionRh034Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesRh034::decider($this->user());
    }

    public function rules(): array
    {
        return [];
    }
}
