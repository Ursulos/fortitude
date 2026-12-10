<?php
declare(strict_types=1);

namespace App\Policies;

use App\Models\Client;
use App\Models\User;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\DB;

final class ClientPolicy
{
    public function viewAny(User $user): bool
    {
        $societeId = SocieteActive::id($user);
        if (in_array($user->acces_groupe, ['complet', 'lecture'], true)) {
            return true;
        }

        return DB::table('user_societes')
            ->where('user_id', $user->id)
            ->where('societe_id', $societeId)
            ->exists();
    }

    public function view(User $user, Client $client): bool
    {
        return $this->viewAny($user) && (int) $client->societe_id === SocieteActive::id($user);
    }

    public function create(User $user): bool
    {
        $societeId = SocieteActive::id($user);
        if ($user->acces_groupe === 'lecture') {
            return false;
        }
        if ($user->acces_groupe === 'complet') {
            return true;
        }

        // En attendant la validation de la matrice complète, seule la direction écrit.
        return DB::table('user_societes')
            ->where('user_id', $user->id)
            ->where('societe_id', $societeId)
            ->where('role', 'direction')
            ->exists();
    }

    public function update(User $user, Client $client): bool
    {
        return $this->create($user) && (int) $client->societe_id === SocieteActive::id($user);
    }

    public function import(User $user): bool
    {
        return $this->create($user);
    }
}
