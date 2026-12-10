<?php
declare(strict_types=1);
namespace App\Http\Requests;
use App\Models\Prospect;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use App\Support\SocieteActive;
final class ProspectCommercialRequest extends FormRequest
{
    public function authorize(): bool
    {
        $prospect = $this->route('prospect');
        return $prospect instanceof Prospect ? Gate::allows('update', $prospect) : Gate::allows('create', Prospect::class);
    }
    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'nom' => ['required', 'string', 'max:200'],
            'contact_nom' => ['nullable', 'string', 'max:150'],
            'telephone' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email:rfc', 'max:150'],
            'source' => ['nullable', 'string', 'max:100'],
            'statut' => ['required', Rule::in(['nouveau', 'qualifie', 'inactif'])],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
