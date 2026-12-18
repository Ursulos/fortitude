<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Véhicule d'une société (patrouille, intervention, transport, remorquage). Isolé par société (scope global). */
final class Vehicule033 extends Model
{
    use AppartientASociete;

    protected $table = 'vehicules_033';
    protected $fillable = ['immatriculation', 'libelle', 'type', 'statut', 'kilometrage', 'assurance_jusqu_au', 'visite_technique_jusqu_au',
        'entretien_prevu_le', 'entretien_prevu_km', 'observations', 'created_by'];
}
