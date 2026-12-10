<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Reclamation;
use App\Support\StatutsReclamation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class ChangerStatutReclamationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $reclamation = $this->route('reclamation');

        return $reclamation instanceof Reclamation
            && Gate::allows('update', $reclamation);
    }

    public function rules(): array
    {
        return [
            'statut' => ['required', 'string', Rule::in(array_keys(StatutsReclamation::LIBELLES))],
        ];
    }
}
