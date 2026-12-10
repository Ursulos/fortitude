<?php
declare(strict_types=1);
namespace App\Models\Concerns;
use App\Support\SocieteActive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
trait AppartientASociete {
    protected static function bootAppartientASociete(): void {
        static::addGlobalScope('societe',function(Builder $query): void {
            if (Auth::check()) $query->where($query->getModel()->qualifyColumn('societe_id'),SocieteActive::id(Auth::user()));
        });
        static::creating(function(Model $model): void {
            $model->societe_id=SocieteActive::id(Auth::user());
        });
    }
}
