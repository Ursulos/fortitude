<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use Illuminate\Support\Facades\DB;

final class FournisseurCommissions implements FournisseurNotifications039
{
    use Outils039;

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('commissions_036') || ! $this->aRole($roles, ['direction', 'comptable'])) {
            return [];
        }
        $r = DB::table('commissions_036')->where('societe_id', $societe)->where('statut', 'a_payer')->selectRaw('COUNT(*) AS n, COALESCE(SUM(montant), 0) AS total, MIN(calculee_le) AS depuis')->first();
        if ((int) $r->n === 0) {
            return [];
        }

        return [$this->element('commissions-a-payer', 1, 'Commissions d’apporteurs à payer', (int) $r->n.' commission(s) pour '.$this->mga($r->total), route('commercial.apporteurs.commissions', ['statut' => 'a_payer'], false), $r->depuis, true)];
    }
}
