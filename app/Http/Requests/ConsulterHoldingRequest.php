<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesHolding;
use Illuminate\Foundation\Http\FormRequest;

final class ConsulterHoldingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return AccesHolding::voir($this->user());
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('annee')) {
            $this->merge(['annee' => now()->format('Y')]);
        }
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['annee' => ['required', 'integer', 'between:2001,2100']];
    }
}
