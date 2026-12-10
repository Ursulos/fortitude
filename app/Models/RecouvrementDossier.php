<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class RecouvrementDossier extends Model
{
    use AppartientASociete;

    protected $table = 'recouvrement_dossiers';
    public $timestamps = false;
    protected $fillable = [
        'client_id', 'statut_dossier', 'promesse_date', 'promesse_montant',
        'prochaine_relance', 'observations',
    ];
}
