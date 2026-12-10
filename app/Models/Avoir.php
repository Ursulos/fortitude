<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class Avoir extends Model
{
    use AppartientASociete;

    protected $table = 'avoirs';
    public $timestamps = false;
    protected $fillable = ['numero', 'date_avoir', 'facture_numero', 'client_id', 'montant', 'motif', 'observations', 'created_by'];
}
