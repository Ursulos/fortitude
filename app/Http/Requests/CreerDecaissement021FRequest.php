<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesTresorerie;
use App\Support\CategoriesDecaissements021F;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreerDecaissement021FRequest extends FormRequest
{
    public function authorize(): bool
    {
        return AccesTresorerie::ecrire($this->user());
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'reference' => ['required','string','max:60',
                Rule::unique('decaissements_021f', 'reference')->where('societe_id', $societe)],
            'date_paiement' => ['required','date_format:Y-m-d','before_or_equal:'.now()->toDateString()],
            'beneficiaire' => ['required','string','max:160'],
            'libelle' => ['required','string','max:200'],
            'categorie' => ['required', Rule::in(array_keys(CategoriesDecaissements021F::LIBELLES))],
            'montant' => ['required','numeric','decimal:0,2','gt:0','max:9999999999999.99'],
            'mode_paiement' => ['required', Rule::in(array_keys(CategoriesDecaissements021F::MODES))],
            'compte_id' => ['nullable','integer',Rule::exists('comptes','id')
                ->where('societe_id',$societe)->where('actif',1)],
            'fournisseur_facture_id' => ['nullable','integer',Rule::exists('fournisseurs_factures','id')
                ->where('societe_id',$societe)],
            'reference_piece' => ['nullable','string','max:100'],
            'observations' => ['nullable','string','max:3000'],
        ];
    }
}
