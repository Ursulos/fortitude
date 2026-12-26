<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use Illuminate\Support\Facades\DB;

final class FournisseurAchats implements FournisseurNotifications039
{
    use Outils039;

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('demandes_achat_038')) {
            return [];
        }
        $els = [];
        $lien = route('achats.index', [], false);
        $base = static fn () => DB::table('demandes_achat_038 as d')->join('users as u', 'u.id', '=', 'd.demandeur_id')->where('d.societe_id', $societe);
        $direction = $this->aRole($roles, ['direction']);

        if ($direction) {
            foreach ($base()->where('d.statut', 'demandee')->orderByRaw("(d.urgence = 'urgente') DESC")->orderBy('d.created_at')->limit(30)->get(['d.id', 'd.objet', 'd.montant_estime', 'd.urgence', 'd.created_at', 'u.nom']) as $d) {
                $els[] = $this->element('achat-a-valider-'.$d->id, $d->urgence === 'urgente' ? 3 : 2, 'Demande d’achat à valider'.($d->urgence === 'urgente' ? ' (urgente)' : ''), $d->objet.' — '.$this->mga($d->montant_estime).' — '.$d->nom, $lien, $d->created_at, true);
            }
        }
        if ($this->aRole($roles, ['direction', 'comptable'])) {
            foreach ($base()->where('d.statut', 'achetee')->when(! $direction, fn ($q) => $q->where('d.depassement', 0))->orderBy('d.updated_at')->limit(30)
                ->get(['d.id', 'd.objet', 'd.montant_reel', 'd.depassement', 'd.updated_at', 'u.nom']) as $d) {
                $els[] = $this->element('achat-a-verifier-'.$d->id, $d->depassement ? 2 : 1, 'Justificatif d’achat à vérifier'.($d->depassement ? ' (dépassement)' : ''), $d->objet.' — payé '.$this->mga($d->montant_reel).' — '.$d->nom, $lien, $d->updated_at, true);
            }
        }
        $aujourdhui = now()->toDateString();
        foreach ($base()->where('d.demandeur_id', $userId)->where('d.statut', 'approuvee')->where('d.valide_jusqu_au', '>=', $aujourdhui)->orderBy('d.valide_jusqu_au')->limit(20)
            ->get(['d.id', 'd.objet', 'd.montant_autorise', 'd.valide_jusqu_au', 'd.decide_le']) as $d) {
            $bientot = (string) $d->valide_jusqu_au <= now()->addDays(2)->toDateString();
            $els[] = $this->element('achat-autorise-'.$d->id, $bientot ? 2 : 1, 'Achat autorisé : vous pouvez acheter', $d->objet.' — jusqu’à '.$this->mga($d->montant_autorise).' — valable jusqu’au '.$this->jma($d->valide_jusqu_au), $lien, $d->decide_le, true);
        }
        foreach ($base()->where('d.demandeur_id', $userId)->whereIn('d.statut', ['refusee', 'annulee'])->where('d.updated_at', '>=', now()->subDays(14))->orderByDesc('d.updated_at')->limit(10)
            ->get(['d.id', 'd.objet', 'd.statut', 'd.motif_decision', 'd.updated_at']) as $d) {
            $els[] = $this->element('achat-'.$d->statut.'-'.$d->id, $d->statut === 'refusee' ? 2 : 1, $d->statut === 'refusee' ? 'Demande d’achat refusée' : 'Demande d’achat annulée', $d->objet.($d->motif_decision ? ' — '.$d->motif_decision : ''), $lien, $d->updated_at, false);
        }

        return $els;
    }
}
