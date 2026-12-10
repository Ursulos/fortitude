<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\TacheOperationnelle;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class AccesTravail018
{
    public static function voir(User $user): bool
    {
        if (! $user->actif) {
            return false;
        }
        if (in_array($user->acces_groupe, ['lecture', 'complet'], true)) {
            return true;
        }
        return self::roleLocal($user, []);
    }

    public static function ecrire(User $user): bool
    {
        if (! $user->actif || $user->acces_groupe === 'lecture') {
            return false;
        }
        return $user->acces_groupe === 'complet'
            || self::roleLocal($user, ['direction', 'comptable', 'commercial', 'recouvrement', 'stock', 'juridique', 'intervenant']);
    }

    public static function gererEquipe(User $user): bool
    {
        if (! self::ecrire($user)) {
            return false;
        }
        return $user->acces_groupe === 'complet' || self::roleLocal($user, ['direction']);
    }

    public static function peutVoir(User $user, TacheOperationnelle $tache): bool
    {
        if (! self::voir($user) || (int) $tache->societe_id !== SocieteActive::id($user)) {
            return false;
        }
        return self::gererEquipe($user)
            || in_array($user->acces_groupe, ['lecture', 'complet'], true)
            || (int) $tache->responsable_user_id === (int) $user->id
            || (int) $tache->created_by === (int) $user->id;
    }

    public static function peutChangerStatut(User $user, TacheOperationnelle $tache): bool
    {
        return self::ecrire($user) && self::peutVoir($user, $tache)
            && (self::gererEquipe($user)
                || (int) $tache->responsable_user_id === (int) $user->id
                || (int) $tache->created_by === (int) $user->id);
    }

    /** Le filtrage vient en plus du global scope societe. */
    public static function filtrerLecture(Builder $query, User $user): Builder
    {
        if (! self::gererEquipe($user) && ! in_array($user->acces_groupe, ['lecture', 'complet'], true)) {
            $query->where(static function (Builder $sous) use ($user): void {
                $sous->where('responsable_user_id', $user->id)
                    ->orWhere('created_by', $user->id);
            });
        }
        return $query;
    }

    public static function responsableAutorise(int $societeId, int $userId): bool
    {
        $user = DB::table('users')->where('id', $userId)->where('actif', 1)->first();
        if ($user === null) {
            return false;
        }
        if ($user->acces_groupe === 'complet') {
            return true;
        }
        return DB::table('user_societes')->where('user_id', $userId)
            ->where('societe_id', $societeId)->exists();
    }

    private static function roleLocal(User $user, array $roles): bool
    {
        $query = DB::table('user_societes')
            ->where('user_id', $user->id)
            ->where('societe_id', SocieteActive::id($user));
        if ($roles !== []) {
            $query->whereIn('role', $roles);
        }
        return $query->exists();
    }
}
