<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Facture;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class ComparerRapprochementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('viewAny', Facture::class);
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $montant = ['nullable', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/'];

        return [
            'annee' => ['required', 'integer', 'between:2000,2100'],
            'facture_ttc' => $montant,
            'encaisse_annee' => $montant,
            'echu' => $montant,
            'total_du' => $montant,
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'facture_ttc.regex' => 'Montant attendu : chiffres et point décimal, deux décimales au maximum.',
            'encaisse_annee.regex' => 'Montant attendu : chiffres et point décimal, deux décimales au maximum.',
            'echu.regex' => 'Montant attendu : chiffres et point décimal, deux décimales au maximum.',
            'total_du.regex' => 'Montant attendu : chiffres et point décimal, deux décimales au maximum.',
        ];
    }
}
