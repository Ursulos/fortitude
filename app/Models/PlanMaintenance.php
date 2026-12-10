<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class PlanMaintenance extends Model
{
    use AppartientASociete;

    protected $table = 'plans_maintenance';
    protected $fillable = ['client_id', 'site_client_id', 'contrat_id', 'objet', 'periodicite',
        'prochaine_visite', 'observations'];
}
