<?php
declare(strict_types=1);

namespace App\Support;

final class ReglesResiliation021J
{
    public static function transition(string $ancien, string $action): bool
    {
        return match ($ancien) {
            'demande' => in_array($action, ['valider', 'annuler'], true),
            'validee' => $action === 'cloturer',
            default => false,
        };
    }

    public static function cleMateriel(int $article, ?int $site, ?string $serie): string
    {
        return $article.'|'.($site === null ? 'SANS_SITE' : $site).'|'.($serie ?? 'SANS_SERIE');
    }
}
