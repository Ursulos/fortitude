<?php
declare(strict_types=1);
namespace App\Models;
use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;
final class EcheanceContrat extends Model
{
    use AppartientASociete;
    protected $table = 'echeances_contrat';
    protected $fillable = [];
}
