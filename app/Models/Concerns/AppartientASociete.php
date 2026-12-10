<?php
declare(strict_types=1);

namespace App\Models\Concerns;

use App\Support\SocieteActive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

trait AppartientASociete
{
    protected static function bootAppartientASociete(): void
    {
        static::addGlobalScope('societe', static function (Builder $query): void {
            $user = Auth::user();
            if ($user === null) {
                $query->whereRaw('1 = 0');
                return;
            }

            $query->where(
                $query->getModel()->qualifyColumn('societe_id'),
                SocieteActive::id($user)
            );
        });

        static::creating(static function (Model $model): void {
            $user = Auth::user();
            abort_if($user === null, 403);
            $model->societe_id = SocieteActive::id($user);
        });
    }
}
