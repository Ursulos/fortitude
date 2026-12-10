<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesDevis025;
use App\Support\CalculDevis025;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class EnregistrerDevis025Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesDevis025::ecrire($this->user());
    }

    /** Les lignes entièrement vides (formulaire à lignes fixes) sont ignorées. */
    protected function prepareForValidation(): void
    {
        $lignes = [];
        foreach ((array) $this->input('lignes', []) as $l) {
            if (! is_array($l)) {
                continue;
            }
            if (trim((string) ($l['designation'] ?? '')) === '' && trim((string) ($l['prix_unitaire_ht'] ?? '')) === '') {
                continue;
            }
            $l['quantite'] = trim((string) ($l['quantite'] ?? '')) === '' ? '1' : trim((string) $l['quantite']);
            $l['frequence'] = trim((string) ($l['frequence'] ?? '')) === '' ? 'ponctuel' : $l['frequence'];
            foreach (['remise_pourcent', 'tva_pourcent'] as $k) {
                $l[$k] = trim((string) ($l[$k] ?? '')) === '' ? '0' : trim((string) $l[$k]);
            }
            $lignes[] = $l;
        }
        $this->merge(['lignes' => $lignes]);
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'objet' => ['required', 'string', 'max:200'],
            'opportunite_id' => ['nullable', 'integer', Rule::exists('opportunites', 'id')->where('societe_id', $societe)],
            'prospect_id' => ['nullable', 'integer', Rule::exists('prospects', 'id')->where('societe_id', $societe)],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'commercial_id' => ['nullable', 'integer', Rule::exists('commerciaux', 'id')->where('societe_id', $societe)->where('actif', 1)],
            'date_devis' => ['required', 'date_format:Y-m-d'],
            'date_validite' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_devis'],
            'conditions' => ['nullable', 'string', 'max:5000'],
            'lignes' => ['required', 'array', 'min:1', 'max:50'],
            'lignes.*.designation' => ['required', 'string', 'max:200'],
            'lignes.*.catalogue_reference_id' => ['nullable', 'integer', Rule::exists('catalogue_references_021', 'id')->where('societe_id', $societe)],
            'lignes.*.frequence' => ['required', Rule::in(CalculDevis025::FREQUENCES)],
            'lignes.*.quantite' => ['required', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'lignes.*.prix_unitaire_ht' => ['required', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'lignes.*.remise_pourcent' => ['required', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'lignes.*.tva_pourcent' => ['required', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'lignes.required' => 'Ajoutez au moins une ligne au devis.',
            'lignes.min' => 'Ajoutez au moins une ligne au devis.',
            'lignes.*.designation.required' => 'Chaque ligne doit avoir une désignation.',
            'lignes.*.quantite.regex' => 'Quantité invalide : nombre positif avec un point décimal, 2 décimales maximum.',
            'lignes.*.prix_unitaire_ht.regex' => 'Prix unitaire invalide : nombre positif avec un point décimal, 2 décimales maximum.',
            'lignes.*.remise_pourcent.regex' => 'Remise invalide (pourcentage, 2 décimales maximum).',
            'lignes.*.tva_pourcent.regex' => 'TVA invalide (pourcentage, 2 décimales maximum).',
            'date_validite.after_or_equal' => 'La validité ne peut pas précéder la date du devis.',
        ];
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} entête et lignes prêtes pour le service */
    public function donnees(): array
    {
        $v = $this->validated();
        $lignes = [];
        foreach ($v['lignes'] as $l) {
            $l['tva_taux'] = (string) BigDecimal::of($l['tva_pourcent'])->dividedBy('100', 4, RoundingMode::HalfUp);
            unset($l['tva_pourcent']);
            $lignes[] = $l;
        }
        unset($v['lignes']);
        return [$v, $lignes];
    }
}
