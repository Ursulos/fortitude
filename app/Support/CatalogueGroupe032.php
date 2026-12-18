<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Sociétés opérationnelles du groupe Fortitude Partners (Madagascar). La holding (Fortitude Partners Ltd, Île Maurice)
 * n'est PAS une société de cette liste : elle est représentée par les comptes à accès groupe (« lecture » / « complet »),
 * afin de ne pas fausser les consolidations (devise, périmètre).
 * Les codes contiennent le nom court de la marque : ThemeSociete019B s'en sert pour appliquer la palette de chaque société.
 */
final class CatalogueGroupe032
{
    /** @var array<string, array{nom:string, couleur:string, activite:string}> */
    public const SOCIETES = [
        'NEXORA' => ['nom' => 'Nexora Solutions', 'couleur' => '#8740C5', 'activite' => 'Développement commercial et coordination'],
        'ARGOS' => ['nom' => 'Argos Vision 24', 'couleur' => '#057EB3', 'activite' => 'Vidéotélésurveillance 24/7'],
        'AEGIS24' => ['nom' => 'Aegis Alarm 24', 'couleur' => '#BF2C45', 'activite' => 'Télésurveillance et alarmes 24/7'],
        'SENTINEL' => ['nom' => 'Sentinel Response', 'couleur' => '#9F7629', 'activite' => 'Intervention et sécurité terrain, gardiennage'],
        'ASTERIA' => ['nom' => 'Asteria Services', 'couleur' => '#376F9C', 'activite' => 'RH, juridique et administratif'],
        'AURION' => ['nom' => 'Aurion', 'couleur' => '#267C4C', 'activite' => 'Finance, facturation et recouvrement'],
    ];

    public const ROLES = ['direction', 'comptable', 'recouvrement', 'commercial', 'stock', 'lecteur', 'juridique', 'intervenant'];

    public const ACCES_GROUPE = ['aucun', 'lecture', 'complet'];
}
