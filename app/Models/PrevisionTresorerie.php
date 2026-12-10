<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class PrevisionTresorerie extends Model
{
    use AppartientASociete;

    protected $table = 'previsions_tresorerie';

    protected $fillable = ['reference', 'libelle', 'sens', 'date_prevue',
        'montant_previsionnel', 'fiabilite', 'observations'];
}
