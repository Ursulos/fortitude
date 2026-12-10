<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class SiteClient extends Model
{
    use AppartientASociete;

    protected $table = 'sites_clients';

    protected $fillable = [
        'code', 'nom', 'adresse', 'commune', 'ville', 'consignes_non_sensibles', 'actif',
    ];

    protected function casts(): array
    {
        return ['actif' => 'boolean'];
    }
}
