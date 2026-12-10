<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Ronde (parcours à points de contrôle) d'un poste de garde. Isolé par société (scope global). */
final class Ronde031 extends Model
{
    use AppartientASociete;

    protected $table = 'rondes_031';
    protected $fillable = ['poste_id', 'nom', 'consignes', 'frequence_min', 'actif', 'created_by'];
}
