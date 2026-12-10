<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\FactureFournisseur;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class EnregistrerPaiementFournisseurRequest extends FormRequest
{
    public function authorize(): bool
    {
        $facture = $this->route('factureFournisseur');
        return $facture instanceof FactureFournisseur && Gate::allows('payer', $facture);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('montant'))) {
            $this->merge(['montant' => trim($this->input('montant'))]);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'montant' => ['required', 'regex:/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/', 'gt:0'],
            'date_paiement' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
