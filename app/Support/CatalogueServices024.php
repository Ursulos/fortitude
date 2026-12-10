<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Catalogue des services qu'une société du groupe peut rendre à une autre.
 * Un mandat donne, pour les rôles du service, le MÊME rôle dans la société cliente, limité aux modules listés.
 * Jamais « direction », « lecteur » ni « stock » : ces rôles restent locaux.
 */
final class CatalogueServices024
{
    public const LECTURE = 'lecture';
    public const ECRITURE = 'ecriture';

    public const SERVICES = [
        'comptabilite' => [
            'libelle' => 'Comptabilité, facturation et recouvrement',
            'roles' => ['comptable', 'recouvrement'],
            'modules' => [
                'clients' => self::LECTURE, 'contrats' => self::LECTURE, 'catalogue' => self::LECTURE,
                'facturation' => self::ECRITURE, 'fournisseurs' => self::ECRITURE, 'tresorerie' => self::ECRITURE,
                'resultats' => self::ECRITURE, 'recouvrement' => self::ECRITURE, 'importations' => self::ECRITURE,
            ],
        ],
        'commercial' => [
            'libelle' => 'Développement commercial',
            'roles' => ['commercial'],
            'modules' => [
                'clients' => self::LECTURE, 'contrats' => self::LECTURE, 'catalogue' => self::LECTURE,
                'commercial' => self::ECRITURE,
            ],
        ],
        'juridique' => [
            'libelle' => 'Juridique et administratif',
            'roles' => ['juridique'],
            'modules' => [
                'clients' => self::LECTURE, 'contrats' => self::LECTURE, 'resiliations' => self::LECTURE,
                'travail' => self::ECRITURE,
            ],
        ],
        'intervention' => [
            'libelle' => 'Intervention et supervision',
            'roles' => ['intervenant'],
            'modules' => [
                'clients' => self::LECTURE, 'contrats' => self::LECTURE, 'operations' => self::ECRITURE,
                'travail' => self::ECRITURE,
            ],
        ],
    ];

    /** Rôles qui n'existent que pour un service : leur profil d'accès est fixé partout, même dans la société d'origine. */
    public const ROLES_SERVICE_SEULS = ['juridique' => 'juridique', 'intervenant' => 'intervention'];

    public static function rolesDeService(string $service): array
    {
        return self::SERVICES[$service]['roles'] ?? [];
    }

    /** @return array<string, string> module => niveau */
    public static function modules(string $service): array
    {
        return self::SERVICES[$service]['modules'] ?? [];
    }
}
