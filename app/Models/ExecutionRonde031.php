<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Exécution d'une ronde avec ses compteurs. Isolé par société (scope global). */
final class ExecutionRonde031 extends Model
{
    use AppartientASociete;

    protected $table = 'executions_ronde_031';
    protected $fillable = ['ronde_id', 'vacation_id', 'agent_id', 'debut', 'fin', 'statut', 'nb_points', 'nb_ok', 'nb_anomalies', 'nb_non_visites', 'observations', 'created_by'];
}
