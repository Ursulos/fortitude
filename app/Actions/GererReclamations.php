<?php
declare(strict_types=1);

namespace App\Actions;

use App\Models\EchangeReclamation;
use App\Models\Reclamation;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class GererReclamations
{
    /** @param array<string, mixed> $donnees */
    public function creer(array $donnees): Reclamation
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        $societe = SocieteActive::id($user);

        return DB::transaction(function () use ($donnees, $user, $societe): Reclamation {
            $reclamation = new Reclamation();
            $reclamation->fill($donnees);
            $reclamation->statut = 'ouverte';
            $reclamation->created_by = $user->id;
            $reclamation->save();
            $this->auditer($societe, (int) $user->id, 'reclamations', (int) $reclamation->id,
                'create', null, $reclamation->getAttributes());

            return $reclamation;
        });
    }

    public function changerStatut(Reclamation $reclamation, string $statut): void
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        $societe = SocieteActive::id($user);
        abort_unless((int) $reclamation->societe_id === $societe, 404);

        DB::transaction(function () use ($reclamation, $statut, $user, $societe): void {
            $verrouillee = Reclamation::query()->whereKey($reclamation->id)
                ->lockForUpdate()->firstOrFail();
            if ($verrouillee->statut === $statut) {
                return;
            }
            $avant = $verrouillee->getAttributes();
            $verrouillee->statut = $statut;
            $verrouillee->save();
            $this->auditer($societe, (int) $user->id, 'reclamations', (int) $verrouillee->id,
                'update', $avant, $verrouillee->getAttributes());
        });
    }

    /** @param array<string, mixed> $donnees */
    public function ajouterEchange(Reclamation $reclamation, array $donnees): EchangeReclamation
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        $societe = SocieteActive::id($user);
        abort_unless((int) $reclamation->societe_id === $societe, 404);

        return DB::transaction(function () use ($reclamation, $donnees, $user, $societe): EchangeReclamation {
            $echange = new EchangeReclamation();
            $echange->fill($donnees);
            $echange->reclamation_id = $reclamation->id;
            $echange->date_echange = str_replace('T', ' ', (string) $donnees['date_echange']).':00';
            $echange->agent_id = $user->id;
            $echange->save();
            $this->auditer($societe, (int) $user->id, 'echanges_reclamations', (int) $echange->id,
                'create', null, $echange->getAttributes());

            return $echange;
        });
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed>|null $apres */
    private function auditer(
        int $societe, int $user, string $table, int $id, string $action,
        ?array $avant, ?array $apres
    ): void {
        DB::table('audit_log')->insert([
            'societe_id' => $societe,
            'user_id' => $user,
            'table_name' => $table,
            'row_id' => $id,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => $apres === null ? null : json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
