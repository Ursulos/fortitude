<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Reporting stratégique : accès direction locale ou lecture/complet groupe, sans écriture. */
final class AccesDirection021L
{
    public static function societe(User $user): bool
    {
        if (! $user->actif) { return false; }
        if (in_array((string) $user->acces_groupe, ['lecture','complet'], true)) { return true; }
        return DB::table('user_societes')->where('user_id',$user->id)
            ->where('societe_id',SocieteActive::id($user))->where('role','direction')->exists();
    }

    public static function groupe(User $user): bool
    {
        return (bool) $user->actif && in_array((string)$user->acces_groupe,['lecture','complet'],true);
    }
}
