<?php
declare(strict_types=1);

namespace App\Support;

final class CategoriesDecaissements021F
{
    public const LIBELLES = [
        'fournisseur' => 'Paiement fournisseur',
        'salaires' => 'Salaires et rémunérations',
        'social' => 'Charges sociales',
        'fiscalite' => 'Impôts et taxes',
        'loyer' => 'Loyers et locaux',
        'exploitation' => 'Charges d’exploitation',
        'stock' => 'Achats et stocks',
        'investissement' => 'Investissement / immobilisation',
        'autre' => 'Autre décaissement',
    ];

    public const MODES = [
        'virement' => 'Virement', 'cheque' => 'Chèque',
        'especes' => 'Espèces', 'mobile_money' => 'Mobile money',
        'carte' => 'Carte', 'autre' => 'Autre',
    ];
}
