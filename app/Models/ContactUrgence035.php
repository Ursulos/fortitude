<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class ContactUrgence035 extends Model
{
    use AppartientASociete;

    protected $table = 'contacts_urgence_035';
    protected $fillable = ['abonne_id', 'ordre', 'nom', 'lien', 'telephone', 'actif', 'created_by'];
}
