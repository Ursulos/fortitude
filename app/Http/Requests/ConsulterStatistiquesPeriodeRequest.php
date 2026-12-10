<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesComptable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ConsulterStatistiquesPeriodeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user !== null && AccesComptable::voir($user);
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('du') && ! $this->has('au')) {
            $this->merge([
                'du' => now()->startOfMonth()->toDateString(),
                'au' => now()->toDateString(),
            ]);
        }
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'du' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'au' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $utc = new DateTimeZone('UTC');
            $du = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $this->input('du'), $utc);
            $au = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $this->input('au'), $utc);
            if (! $du || ! $au) {
                return;
            }
            if ($au < $du) {
                $validator->errors()->add('au', 'La date de fin doit être supérieure ou égale à la date de début.');
                return;
            }
            $premierLundi = $du->modify('monday this week');
            $dernierLundi = $au->modify('monday this week');
            $semaines = intdiv((int) $premierLundi->diff($dernierLundi)->days, 7);
            // Comparaison entière : une plage de 60 semaines contient au maximum 59 écarts hebdomadaires.
            if ($semaines > 59) {
                $validator->errors()->add('au', 'La période ne peut pas couvrir plus de 60 semaines calendaires.');
            }
        });
    }
}
