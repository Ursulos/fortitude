<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Vacation (plage de présence d'un agent sur un poste). Isolée par société. */
final class Vacation030 extends Model
{
    use AppartientASociete;

    protected $table = 'vacations_030';
    protected $fillable = ['poste_id', 'agent_id', 'debut', 'fin', 'statut', 'arrivee_le', 'depart_le', 'observations', 'created_by'];
}
