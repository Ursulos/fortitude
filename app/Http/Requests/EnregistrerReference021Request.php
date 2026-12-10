<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesCatalogue021;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class EnregistrerReference021Request extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && AccesCatalogue021::ecrire($this->user());
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        if (is_string($code)) {
            $this->merge(['code' => strtoupper(trim($code))]);
        }
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        $reference = $this->route('reference');
        $unicite = Rule::unique('catalogue_references_021', 'code')
            ->where('societe_id', $societe);
        if ($reference !== null && $this->routeIs('catalogue021.update')) {
            $unicite->ignore((int) $reference);
        }
        return [
            'code' => ['required', 'string', 'max:30', 'regex:/\A[A-Z0-9][A-Z0-9._-]*\z/D', $unicite],
            'nom' => ['required', 'string', 'max:160'],
            'categorie' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:2000'],
            'nature' => ['required', Rule::in(['produit', 'service'])],
            'frequence' => ['required', Rule::in(['ponctuel', 'mensuel', 'trimestriel', 'annuel'])],
            'unite' => ['required', Rule::in(['unite', 'heure', 'jour', 'mois', 'forfait'])],
            // Préserver les DECIMAL MySQL : saisie à virgule interdite, max. 2 décimales.
            'prix_ht' => ['required', 'string', 'regex:/\A[0-9]{1,13}(?:\.[0-9]{1,2})?\z/D'],
            // 0.2000 = 20 %. Aucune TVA forcée à 20 % : valeur par référence.
            'tva_taux' => ['required', 'string', 'regex:/\A(?:0(?:\.[0-9]{1,4})?|1(?:\.0{1,4})?)\z/D'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('nature') === 'produit' && $this->input('frequence') !== 'ponctuel') {
                $validator->errors()->add('frequence', 'Un produit doit être facturé ponctuellement dans cette première version.');
            }
        });
    }
}
