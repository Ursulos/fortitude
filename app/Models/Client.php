<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class Client extends Model
{
    use AppartientASociete;

    protected $table = 'clients';
    public $timestamps = false;

    protected $fillable = [
        'code', 'nom', 'agence_id', 'telephone', 'email', 'observations', 'actif',
    ];

    protected function casts(): array
    {
        return ['actif' => 'boolean'];
    }
}
