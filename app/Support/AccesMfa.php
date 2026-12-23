<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccesMfa
{
    /**
     * 038 : exception de commodité réservée aux comptes de test (domaine @fortitude.test), uniquement en environnement local ou de test
     * et seulement si FORTITUDE_TEST_SANS_MFA=true. Jamais appliquée en production ni à un compte réel.
     */
    private static function compteDeTest(User $user): bool
    {
        return (bool) config('fortitude.test_sans_mfa', false) && app()->environment('local', 'testing')
            && str_ends_with(mb_strtolower((string) $user->email), '@'.config('fortitude.domaine_test', 'fortitude.test'));
    }

    public static function requis(User $user): bool
    {
        if (self::compteDeTest($user)) {
            return false;
        }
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
