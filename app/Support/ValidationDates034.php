<?php
declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Lecture stricte d'une date AAAA-MM-JJ : jamais d'exception brute, toujours un message de validation. */
final class ValidationDates034
{
    public static function jour(mixed $valeur, string $champ, bool $obligatoire = false): ?CarbonImmutable
    {
        $s = trim((string) $valeur);
        if ($s === '') {
            if ($obligatoire) {
                throw ValidationException::withMessages([$champ => 'Date obligatoire.']);
            }

            return null;
        }
        try {
            $d = CarbonImmutable::createFromFormat('!Y-m-d', $s);
        } catch (\Throwable) {
            $d = false;
        }
        if (! $d instanceof CarbonImmutable || $d->format('Y-m-d') !== $s || $d->year < 2000 || $d->year > 2100) {
            throw ValidationException::withMessages([$champ => 'Date invalide (format AAAA-MM-JJ).']);
        }

        return $d;
    }
}
