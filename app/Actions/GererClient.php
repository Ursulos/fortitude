<?php
declare(strict_types=1);

namespace App\Actions;

use App\Models\Client;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class GererClient
{
    /** @param array<string, mixed> $donnees */
    public function creer(array $donnees): Client
    {
        return DB::transaction(function () use ($donnees): Client {
            $client = Client::query()->create($donnees);
            $this->journaliser($client, 'create', null, $client->getAttributes());
            return $client;
        });
    }

    /** @param array<string, mixed> $donnees */
    public function modifier(Client $client, array $donnees): Client
    {
        return DB::transaction(function () use ($client, $donnees): Client {
            $avant = $client->getAttributes();
            $client->fill($donnees);
            if (! $client->isDirty()) {
                return $client;
            }

            $client->save();
            $this->journaliser($client, 'update', $avant, $client->getAttributes());
            return $client;
        });
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed>|null $apres */
    private function journaliser(Client $client, string $action, ?array $avant, ?array $apres): void
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        DB::table('audit_log')->insert([
            'societe_id' => SocieteActive::id($user),
            'user_id' => $user->id,
            'table_name' => 'clients',
            'row_id' => $client->id,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => $apres === null ? null : json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
