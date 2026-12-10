<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class ContactClient extends Model
{
    use AppartientASociete;

    protected $table = 'contacts_clients';

    protected $fillable = [
        'nom', 'fonction', 'telephone', 'email', 'type_contact', 'canal_prefere',
        'contact_autorise', 'consentement_source', 'consentement_date',
        'est_principal', 'actif',
    ];

    protected function casts(): array
    {
        return [
            'contact_autorise' => 'boolean',
            'est_principal' => 'boolean',
            'actif' => 'boolean',
            'consentement_date' => 'datetime',
        ];
    }
}
