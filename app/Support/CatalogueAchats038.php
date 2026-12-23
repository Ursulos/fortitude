<?php
declare(strict_types=1);

namespace App\Support;

final class CatalogueAchats038
{
    public const CATEGORIES = ['fournitures' => 'Fournitures et papeterie', 'carburant' => 'Carburant', 'transport' => 'Transport et déplacement', 'entretien' => 'Entretien et réparation',
        'equipement' => 'Équipement et matériel', 'autre' => 'Autre'];
    public const URGENCES = ['normale' => 'Normale', 'urgente' => 'Urgente'];
    public const STATUTS = ['demandee' => 'En attente de validation', 'approuvee' => 'Approuvée : achat autorisé', 'refusee' => 'Refusée', 'annulee' => 'Annulée',
        'achetee' => 'Achat déclaré', 'verifiee' => 'Justificatif vérifié'];
    public const MONTANT_MAX = 1000000000;
    public const VALIDITE_DEFAUT_JOURS = 14;
}
