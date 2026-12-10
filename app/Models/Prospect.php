<?php
declare(strict_types=1);
namespace App\Models;
use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;
final class Prospect extends Model
{
    use AppartientASociete;
    protected $table = 'prospects';
    protected $fillable = ['nom', 'contact_nom', 'telephone', 'email', 'source', 'statut', 'client_id', 'notes'];
}
