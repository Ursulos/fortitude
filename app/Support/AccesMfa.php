<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccesMfa
{
    public static function requis(User $user): bool
    {
        if (in_array((string) $user->acces_groupe, ['complet', 'lecture'], true)) {
            return true;
        }

        // 024 : tout accès issu d'un mandat (accès à une autre société) exige la double authentification.
        $mandats = \App\Services\MandatsService024::installe();

        return DB::table('user_societes')
            ->where('user_id', $user->id)
            ->where(static function ($q) use ($mandats): void {
                $q->whereIn('role', ['direction', 'comptable', 'juridique']); // 034 : le rôle juridique (RH) accède aux dossiers du personnel
                if ($mandats) {
                    $q->orWhereNotNull('mandat_id');
                }
            })
            ->exists();
    }

    public static function confirme(User $user): bool
    {
        return DB::table('user_mfa_credentials')->where('user_id', $user->id)
            ->whereNotNull('confirmed_at')->exists();
    }

    public static function sessionValidee(User $user): bool
    {
        return (int) session('fortitude_mfa_user_id', 0) === (int) $user->id;
    }
}
