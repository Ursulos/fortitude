<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Incident de la main courante. Isolé par société (scope global). */
final class Incident031 extends Model
{
    use AppartientASociete;

    protected $table = 'incidents_031';
    protected $fillable = ['poste_id', 'vacation_id', 'agent_id', 'execution_id', 'survenu_le', 'type', 'gravite', 'description', 'mesures_prises', 'statut', 'clos_le', 'ticket_id', 'declare_par'];
}
