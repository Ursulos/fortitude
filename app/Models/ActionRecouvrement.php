<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class ActionRecouvrement extends Model
{
    use AppartientASociete;

    protected $table = 'actions_recouvrement';
    public $timestamps = false;
    protected $fillable = ['client_id', 'date_action', 'canal', 'commentaire', 'user_id'];
}
