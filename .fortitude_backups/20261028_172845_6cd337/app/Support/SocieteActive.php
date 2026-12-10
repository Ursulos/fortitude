<?php
declare(strict_types=1);
namespace App\Support;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Auth\Access\AuthorizationException;
final class SocieteActive {
    public static function id(User $user): int {
        $id=(int) session('societe_active_id',0);
        if ($id < 1) { throw new AuthorizationException('Aucune société active.'); }
        if ($user->acces_groupe === 'complet' || $user->acces_groupe === 'lecture') {
            if (DB::table('societes')->where('id',$id)->where('actif',1)->exists()) return $id;
        } elseif (DB::table('user_societes')->where('user_id',$user->id)->where('societe_id',$id)->exists()) {
            return $id;
        }
        throw new AuthorizationException('Société non autorisée.');
    }
}
