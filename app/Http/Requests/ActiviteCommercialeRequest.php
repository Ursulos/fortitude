<?php
declare(strict_types=1);
namespace App\Http\Requests;
use App\Models\Opportunite;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
final class ActiviteCommercialeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $opportunite = $this->route('opportunite');
        return $opportunite instanceof Opportunite && Gate::allows('update', $opportunite);
    }
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(['appel', 'email', 'visite', 'rendez_vous', 'relance', 'note'])],
            'date_activite' => ['required', 'date'],
            'compte_rendu' => ['required', 'string', 'max:4000'],
            'prochaine_relance' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
