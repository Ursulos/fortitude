<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Salarié ou collaborateur d'une société (dossier minimal, sans salaire ni pièce d'identité). Isolé par société. */
final class Salarie034 extends Model
{
    use AppartientASociete;

    protected $table = 'salaries_034';
    protected $fillable = ['matricule', 'nom', 'prenom', 'fonction', 'type_contrat', 'date_entree', 'date_fin_contrat', 'date_sortie', 'statut',
        'telephone', 'email', 'user_id', 'agent_id', 'conges_annuels_jours', 'observations', 'created_by'];
}
