<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class LigneDevisCommercial025 extends Model
{
    use AppartientASociete;

    protected $table = 'lignes_devis_commerciaux_025';
    protected $fillable = ['devis_id', 'ordre', 'catalogue_reference_id', 'designation', 'frequence',
        'quantite', 'prix_unitaire_ht', 'remise_pourcent', 'tva_taux', 'total_ht', 'total_tva'];
}
