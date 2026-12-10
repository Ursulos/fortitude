<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class SocieteActive
{
    public static function id(User $user): int
    {
        $societeId = (int) session('societe_active_id', 0);
        if ($societeId < 1 || ! $user->actif) {
            throw new AuthorizationException('Aucune société active autorisée.');
        }

        $societeActive = DB::table('societes')
            ->where('id', $societeId)
            ->where('actif', 1)
            ->exists();

        if (! $societeActive) {
            throw new AuthorizationException('Société inactive ou inexistante.');
        }

        if (in_array($user->acces_groupe, ['complet', 'lecture'], true)) {
            return $societeId;
        }

        $autorise = DB::table('user_societes')
            ->where('user_id', $user->id)
            ->where('societe_id', $societeId)
            ->exists();

        if (! $autorise) {
            throw new AuthorizationException('Société non autorisée.');
        }

        return $societeId;
    }
}
