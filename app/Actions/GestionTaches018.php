<?php
declare(strict_types=1);

namespace App\Actions;

use App\Models\TacheOperationnelle;
use App\Models\User;
use App\Support\AccesTravail018;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class GestionTaches018
{
    /** @param array<string, mixed> $donnees */
    public function creer(User $acteur, array $donnees): TacheOperationnelle
    {
        $societe = SocieteActive::id($acteur);
        if (! AccesTravail018::ecrire($acteur)) {
            abort(403);
        }
        if (! AccesTravail018::responsableAutorise($societe, (int) $donnees['responsable_user_id'])) {
            throw ValidationException::withMessages([
                'responsable_user_id' => 'Responsable inactif ou sans habilitation dans cette société.',
            ]);
        }
        return DB::transaction(function () use ($acteur, $donnees, $societe): TacheOperationnelle {
            $clientId = isset($donnees['client_id']) ? (int) $donnees['client_id'] : null;
            foreach (['ticket_id' => 'tickets_services', 'contrat_id' => 'contrats_clients'] as $cle => $table) {
                if (empty($donnees[$cle])) {
                    continue;
                }
                $parent = DB::table($table)->where('societe_id', $societe)
                    ->where('id', (int) $donnees[$cle])->first(['client_id']);
                if ($parent === null) {
                    throw ValidationException::withMessages([$cle => 'Enregistrement inexistant dans la société active.']);
                }
                if ($clientId !== null && $clientId !== (int) $parent->client_id) {
                    throw ValidationException::withMessages([$cle => 'Le client ne correspond pas au rattachement choisi.']);
                }
                $clientId = (int) $parent->client_id;
            }
            $tache = new TacheOperationnelle();
            $tache->fill([
                'responsable_user_id' => (int) $donnees['responsable_user_id'],
                'client_id' => $clientId,
                'ticket_id' => isset($donnees['ticket_id']) ? (int) $donnees['ticket_id'] : null,
                'contrat_id' => isset($donnees['contrat_id']) ? (int) $donnees['contrat_id'] : null,
                'titre' => trim($donnees['titre']),
                'description' => $donnees['description'] ?? null,
                'priorite' => $donnees['priorite'],
                'echeance_le' => $donnees['echeance_le'],
            ]);
            $tache->created_by = $acteur->id;
            $tache->save();
            $this->auditer($acteur, $societe, $tache->id, 'create', null, $this->etatAudit($tache));
            if ((int) $tache->responsable_user_id !== (int) $acteur->id) {
                $this->notifier($societe, (int) $tache->responsable_user_id, 'tache_attribuee',
                    'Nouvelle tâche attribuée', $tache);
            }
            return $tache;
        });
    }

    public function changerStatut(User $acteur, TacheOperationnelle $tache, string $statut): void
    {
        if (! AccesTravail018::peutChangerStatut($acteur, $tache)) {
            abort(403);
        }
        DB::transaction(function () use ($acteur, $tache, $statut): void {
            $verrou = TacheOperationnelle::query()->whereKey($tache->id)->lockForUpdate()->firstOrFail();
            $transitions = [
                'a_faire' => ['en_cours', 'terminee', 'annulee'],
                'en_cours' => ['terminee', 'annulee'],
                'terminee' => [],
                'annulee' => [],
            ];
            if (! in_array($statut, $transitions[$verrou->statut] ?? [], true)) {
                throw ValidationException::withMessages(['statut' => 'Transition impossible ou déjà enregistrée.']);
            }
            if ($statut === 'annulee' && ! AccesTravail018::gererEquipe($acteur)
                && (int) $verrou->created_by !== (int) $acteur->id) {
                abort(403);
            }
            $avant = $this->etatAudit($verrou);
            $verrou->statut = $statut;
            $verrou->terminee_at = $statut === 'terminee' ? now() : null;
            $verrou->save();
            $this->auditer($acteur, (int) $verrou->societe_id, (int) $verrou->id,
                'update', $avant, $this->etatAudit($verrou));
            if (in_array($statut, ['terminee', 'annulee'], true)
                && (int) $verrou->created_by !== (int) $acteur->id) {
                $this->notifier((int) $verrou->societe_id, (int) $verrou->created_by,
                    'tache_statut', 'Tâche mise à jour', $verrou);
            }
        });
    }

    public function marquerNotificationLue(User $acteur, int $notificationId): bool
    {
        if (! AccesTravail018::ecrire($acteur)) {
            abort(403);
        }
        $societe = SocieteActive::id($acteur);
        return DB::table('notifications')->where('id', $notificationId)
            ->where('user_id', $acteur->id)->where('societe_id', $societe)
            ->whereIn('type', ['tache_attribuee', 'tache_statut'])
            ->whereNull('lue_at')->update(['lue_at' => now()]) === 1;
    }

    private function notifier(int $societe, int $user, string $type, string $titre,
        TacheOperationnelle $tache): void
    {
        DB::table('notifications')->insert([
            'societe_id' => $societe,
            'user_id' => $user,
            'type' => $type,
            'titre' => $titre,
            'corps' => mb_substr($tache->titre, 0, 180),
            'lien' => '/travail/taches/'.(int) $tache->id,
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function etatAudit(TacheOperationnelle $tache): array
    {
        return [
            'responsable_user_id' => (int) $tache->responsable_user_id,
            'client_id' => $tache->client_id,
            'ticket_id' => $tache->ticket_id,
            'contrat_id' => $tache->contrat_id,
            'titre' => $tache->titre,
            'priorite' => $tache->priorite,
            'statut' => $tache->statut,
            'echeance_le' => $tache->echeance_le,
        ];
    }

    private function auditer(User $acteur, int $societe, int $id, string $action,
        ?array $avant, ?array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe,
            'user_id' => $acteur->id,
            'table_name' => 'taches_operationnelles',
            'row_id' => $id,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => $apres === null ? null : json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
