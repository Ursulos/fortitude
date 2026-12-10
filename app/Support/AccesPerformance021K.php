<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccesPerformance021K
{
    public static function voir(User $user): bool
    {
        if (!$user->actif) { return false; }
        return AccesCommercial::voir($user);
    }

    public static function administrer(User $user): bool
    {
        if (!$user->actif || $user->acces_groupe === 'lecture') { return false; }
        if ($user->acces_groupe === 'complet') { return true; }
        return DB::table('user_societes')->where('user_id', $user->id)
            ->where('societe_id', SocieteActive::id($user))
            ->where('role','direction')->exists();
    }
}
