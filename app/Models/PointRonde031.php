<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Point de contrôle d'une ronde. Isolé par société (scope global). */
final class PointRonde031 extends Model
{
    use AppartientASociete;

    protected $table = 'points_ronde_031';
    protected $fillable = ['ronde_id', 'ordre', 'libelle', 'repere', 'actif'];
}
