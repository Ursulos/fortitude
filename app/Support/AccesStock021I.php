<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Lecture groupe sans droit d'écriture ; isolation par société active. */
final class AccesStock021I
{
    public static function voir(User $user): bool
    {
        if (! $user->actif) { return false; }
        if (in_array((string)$user->acces_groupe, ['lecture','complet'], true)) { return true; }
        return self::membre($user, ['direction','stock','comptable','commercial','recouvrement','lecteur']);
    }

    public static function ecrire(User $user): bool
    {
        if (! $user->actif || $user->acces_groupe === 'lecture') { return false; }
        if ($user->acces_groupe === 'complet') { return true; }
        return self::membre($user, ['direction','stock']);
    }

    private static function membre(User $user, array $roles): bool
    {
        return DB::table('user_societes')->where('societe_id', SocieteActive::id($user))
            ->where('user_id', $user->id)->whereIn('role', $roles)->exists();
    }
}
