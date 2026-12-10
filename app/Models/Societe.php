<?php
declare(strict_types=1);
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
final class Societe extends Model {
    protected $table='societes';
    public $timestamps=false;
    protected $fillable=['code','nom','couleur','devise','tva_taux','delai_client_jours','actif'];
}
