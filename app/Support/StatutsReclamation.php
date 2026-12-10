<?php
declare(strict_types=1);

namespace App\Support;

final class StatutsReclamation
{
    // Statuts métier proposés pour le pilote. La colonne SQL reste VARCHAR(40).
    public const LIBELLES = [
        'ouverte' => 'Ouverte',
        'en_cours' => 'En cours',
        'resolue' => 'Résolue',
        'fermee' => 'Fermée',
    ];

    public const TYPES_ECHANGE = [
        'telephone' => 'Téléphone',
        'email' => 'E-mail',
        'courrier' => 'Courrier',
        'reunion' => 'Réunion',
        'note' => 'Note interne',
    ];

    public static function libelle(string $statut): string
    {
        return self::LIBELLES[$statut] ?? $statut;
    }

    public static function libelleEchange(?string $type): string
    {
        return self::TYPES_ECHANGE[$type ?? ''] ?? ($type ?: 'Non précisé');
    }
}
