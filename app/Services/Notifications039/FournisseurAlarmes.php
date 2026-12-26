<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use App\Support\CatalogueAlarmes035;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class FournisseurAlarmes implements FournisseurNotifications039
{
    use Outils039;

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('alarmes_035') || ! $this->aRole($roles, ['direction', 'intervenant'])) {
            return [];
        }
        $els = [];
        $maintenant = now();
        foreach (DB::table('alarmes_035 as al')->join('abonnes_alarme_035 as ab', 'ab.id', '=', 'al.abonne_id')->join('sites_clients as s', 's.id', '=', 'ab.site_client_id')
            ->where('al.societe_id', $societe)->where('al.statut', 'nouvelle')->orderBy('al.priorite')->orderBy('al.recu_le')->limit(30)
            ->get(['al.id', 'al.type', 'al.zone', 'al.priorite', 'al.recu_le', 'al.delai_cible_secondes', 'ab.numero_abonne', 's.nom as site']) as $a) {
            $attente = $maintenant->timestamp - Carbon::parse($a->recu_le)->timestamp;
            $horsDelai = $attente > (int) $a->delai_cible_secondes;
            $els[] = $this->element('alarme-nouvelle-'.$a->id, 3, 'Alarme à prendre en charge'.($horsDelai ? ' — HORS DÉLAI' : ''),
                (CatalogueAlarmes035::TYPES[$a->type] ?? $a->type).($a->zone ? ' ('.$a->zone.')' : '').' — '.$a->site.' ('.$a->numero_abonne.') — reçue à '.Carbon::parse($a->recu_le)->format('H:i'),
                route('operations.alarmes.show', $a->id, false), $a->recu_le, true);
        }

        return $els;
    }
}
