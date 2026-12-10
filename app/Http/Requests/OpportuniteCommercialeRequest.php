<?php
declare(strict_types=1);
namespace App\Http\Requests;
use App\Models\Opportunite;
use App\Models\Prospect;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
final class OpportuniteCommercialeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $opportunite = $this->route('opportunite');
        if ($opportunite instanceof Opportunite) {
            return Gate::allows('update', $opportunite);
        }
        $prospect = $this->route('prospect');
        return $prospect instanceof Prospect && Gate::allows('view', $prospect)
            && Gate::allows('create', Opportunite::class);
    }
    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'titre' => ['required', 'string', 'max:200'],
            'etape' => ['required', Rule::in(['qualification', 'proposition', 'negociation', 'gagne', 'perdu'])],
            'montant_estime_ht' => ['nullable', 'decimal:0,2', 'numeric', 'min:0', 'max:9999999999999.99'],
            'probabilite' => ['nullable', 'integer', 'between:0,100'],
            'cloture_prevue' => ['nullable', 'date_format:Y-m-d'],
            'devis_id' => ['nullable', 'integer', Rule::exists('devis', 'id')->where('societe_id', $societe)],
            'proforma_id' => ['nullable', 'integer', Rule::exists('proformas', 'id')->where('societe_id', $societe)],
            'notes' => ['nullable', 'string', 'max:5000'],
        ];
    }
}
