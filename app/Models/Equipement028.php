<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Équipement installé chez un client (parc). Isolé par société (scope global). */
final class Equipement028 extends Model
{
    use AppartientASociete;

    protected $table = 'equipements_028';
    protected $fillable = ['client_id', 'site_client_id', 'contrat_id', 'article_id', 'designation', 'categorie', 'marque_modele',
        'numero_serie', 'emplacement', 'date_installation', 'garantie_jusqu_au', 'statut', 'mouvement_id', 'created_by'];
}
