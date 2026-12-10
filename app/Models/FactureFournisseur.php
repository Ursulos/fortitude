<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class FactureFournisseur extends Model
{
    use AppartientASociete;

    protected $table = 'fournisseurs_factures';
    public $timestamps = false;

    /** Les paiements sont modifiés uniquement par l'action transactionnelle. */
    protected $fillable = [
        'reference', 'fournisseur', 'categorie', 'agence_id', 'date_facture',
        'delai_jours', 'montant_ttc', 'observations',
    ];
}
