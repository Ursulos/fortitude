<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Sortie d'un véhicule (journal de bord). Isolée par société (scope global). */
final class SortieVehicule033 extends Model
{
    use AppartientASociete;

    protected $table = 'sorties_vehicule_033';
    protected $fillable = ['vehicule_id', 'agent_id', 'poste_id', 'incident_id', 'motif', 'objet', 'depart_le', 'retour_le', 'km_depart', 'km_retour',
        'statut', 'ouverte', 'observations', 'created_by'];
}
