<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Agent de sécurité d'une société. Isolé par société (scope global). */
final class Agent030 extends Model
{
    use AppartientASociete;

    protected $table = 'agents_030';
    protected $fillable = ['matricule', 'nom', 'prenom', 'telephone', 'user_id', 'qualification', 'habilitation_jusqu_au',
        'statut', 'date_entree', 'date_sortie', 'observations', 'created_by'];
}
