<?php
declare(strict_types=1);
namespace App\Models;
use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;
final class ActiviteCommerciale extends Model
{
    use AppartientASociete;
    protected $table = 'activites_commerciales';
    protected $fillable = ['opportunite_id', 'type', 'date_activite', 'compte_rendu', 'prochaine_relance'];
}
