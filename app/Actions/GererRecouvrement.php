<?php
declare(strict_types=1);

namespace App\Actions;

use App\Models\ActionRecouvrement;
use App\Models\Client;
use App\Models\RecouvrementDossier;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class GererRecouvrement
{
    /** @param array<string, mixed> $donnees */
    public function dossier(Client $client, array $donnees): void
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        $societe = SocieteActive::id($user);
        abort_unless((int) $client->societe_id === $societe, 404);

        DB::transaction(function () use ($client, $donnees, $user, $societe): void {
            $dossier = RecouvrementDossier::query()->where('client_id', $client->id)
                ->lockForUpdate()->first();
            $avant = $dossier?->only([
                'statut_dossier', 'promesse_date', 'promesse_montant', 'prochaine_relance', 'observations',
            ]);
            $cree = $dossier === null;
            if ($cree) {
                $dossier = new RecouvrementDossier();
                $dossier->client_id = $client->id;
            }
            $dossier->fill($donnees);
            $dossier->save();
            DB::table('audit_log')->insert([
                'societe_id' => $societe,
                'user_id' => $user->id,
                'table_name' => 'recouvrement_dossiers',
                'row_id' => $dossier->id,
                'action' => $cree ? 'create' : 'update',
                'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
                'apres' => json_encode($dossier->only([
                    'client_id', 'statut_dossier', 'promesse_date', 'promesse_montant',
                    'prochaine_relance', 'observations',
                ]), JSON_THROW_ON_ERROR),
            ]);
        });
    }

    /** @param array<string, mixed> $donnees */
    public function action(Client $client, array $donnees): void
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        $societe = SocieteActive::id($user);
        abort_unless((int) $client->societe_id === $societe, 404);

        DB::transaction(function () use ($client, $donnees, $user, $societe): void {
            $action = new ActionRecouvrement();
            $action->fill($donnees);
            $action->client_id = $client->id;
            $action->user_id = $user->id;
            $action->save();
            DB::table('audit_log')->insert([
                'societe_id' => $societe,
                'user_id' => $user->id,
                'table_name' => 'actions_recouvrement',
                'row_id' => $action->id,
                'action' => 'create',
                'avant' => null,
                'apres' => json_encode($action->only([
                    'client_id', 'date_action', 'canal', 'commentaire', 'user_id',
                ]), JSON_THROW_ON_ERROR),
            ]);
        });
    }
}
