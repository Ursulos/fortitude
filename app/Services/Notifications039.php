<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Services\Notifications039\FournisseurAchats;
use App\Services\Notifications039\FournisseurAlarmes;
use App\Services\Notifications039\FournisseurCommissions;
use App\Services\Notifications039\FournisseurInterventions;
use App\Services\Notifications039\FournisseurNotifications039;
use App\Services\Notifications039\FournisseurRh;
use App\Services\Notifications039\FournisseurVehicules;
use App\Support\SocieteActive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Centre de notifications. Les éléments sont calculés à partir de l'état des données (voir FournisseurNotifications039) : ce qui est
 * « à traiter » reste affiché tant que ce n'est pas réglé, les informations disparaissent une fois lues (ou après leur durée de vie).
 * Seuls les membres directs d'une société reçoivent des notifications de cette société.
 */
final class Notifications039
{
    public const NIVEAUX = [1 => 'Information', 2 => 'Important', 3 => 'Urgent'];
    public const DUREE_VIE_INFO_JOURS = 14;
    public const CACHE_SECONDES = 15;

    /** @return list<class-string<FournisseurNotifications039>> */
    private function fournisseurs(): array
    {
        return [FournisseurAchats::class, FournisseurAlarmes::class, FournisseurInterventions::class, FournisseurRh::class, FournisseurVehicules::class, FournisseurCommissions::class];
    }

    /** @return list<string> */
    public function roles(int $userId, int $societe): array
    {
        return DB::table('user_societes')->where('user_id', $userId)->where('societe_id', $societe)->whereNull('mandat_id')->pluck('role')->map(fn ($r) => strtolower((string) $r))->unique()->values()->all();
    }

    /**
     * Éléments d'un utilisateur dans une société : urgents d'abord, puis par date décroissante. Les informations déjà lues ou trop
     * anciennes sont exclues.
     *
     * @return list<array{cle:string, niveau:int, titre:string, message:string, lien:string, date:string, actionnable:bool, societe_id:int}>
     */
    public function elements(int $userId, int $societe): array
    {
        $user = DB::table('users')->where('id', $userId)->where('actif', 1)->first(['id', 'acces_groupe']);
        if ($user === null || $user->acces_groupe !== 'aucun') {
            return [];
        }
        $roles = $this->roles($userId, $societe);
        if ($roles === []) {
            return [];
        }
        $els = [];
        foreach ($this->fournisseurs() as $classe) {
            foreach (app($classe)->elements($userId, $roles, $societe) as $e) {
                $els[] = $e + ['societe_id' => $societe];
            }
        }
        if ($els === []) {
            return [];
        }
        $lues = DB::table('notifications_lues_039')->where('user_id', $userId)->whereIn('cle', array_column($els, 'cle'))->pluck('cle')->flip();
        $limite = now()->subDays(self::DUREE_VIE_INFO_JOURS)->timestamp;
        $els = array_values(array_filter($els, static function (array $e) use ($lues, $limite): bool {
            if ($e['actionnable']) {
                return true;
            }

            return ! isset($lues[$e['cle']]) && ($e['date'] === '' || strtotime($e['date']) >= $limite);
        }));
        usort($els, static fn (array $a, array $b): int => [$b['niveau'], $b['date']] <=> [$a['niveau'], $a['date']]);

        return $els;
    }

    /** @return array{total:int, urgents:int} compteurs de la cloche (courte mise en cache pour alléger les pages et le rafraîchissement) */
    public function compter(User $user): array
    {
        try {
            $societe = SocieteActive::id($user);
        } catch (AuthorizationException) {
            return ['total' => 0, 'urgents' => 0];
        }

        return Cache::remember('notif039.'.$user->id.'.'.$societe, self::CACHE_SECONDES, function () use ($user, $societe): array {
            $els = $this->elements((int) $user->id, $societe);

            return ['total' => count($els), 'urgents' => count(array_filter($els, static fn (array $e): bool => $e['niveau'] === 3))];
        });
    }

    public function marquerLue(User $user, string $cle): void
    {
        $cle = mb_substr(trim($cle), 0, 120);
        if ($cle === '') {
            return;
        }
        DB::table('notifications_lues_039')->updateOrInsert(['user_id' => $user->id, 'cle' => $cle], ['lue_le' => now()]);
        $this->oublier($user);
    }

    /** Marque comme lues toutes les informations affichées (jamais les éléments « à traiter »). */
    public function toutLire(User $user, int $societe): int
    {
        $n = 0;
        foreach ($this->elements((int) $user->id, $societe) as $e) {
            if (! $e['actionnable']) {
                DB::table('notifications_lues_039')->updateOrInsert(['user_id' => $user->id, 'cle' => $e['cle']], ['lue_le' => now()]);
                $n++;
            }
        }
        $this->oublier($user);

        return $n;
    }

    private function oublier(User $user): void
    {
        try {
            Cache::forget('notif039.'.$user->id.'.'.SocieteActive::id($user));
        } catch (AuthorizationException) {
            // société active non autorisée : rien à oublier
        }
    }
}
