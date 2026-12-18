<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Demande ou décision de congé d'un salarié. Isolée par société. */
final class Conge034 extends Model
{
    use AppartientASociete;

    protected $table = 'conges_034';
    protected $fillable = ['salarie_id', 'type', 'debut', 'fin', 'jours', 'statut', 'motif', 'decide_par', 'decide_le', 'motif_decision', 'created_by'];
}
