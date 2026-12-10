<?php
declare(strict_types=1);

namespace App\Actions;

use App\Models\Client;
use App\Models\ContactClient;
use App\Models\SiteClient;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class GererFicheClient360
{
    /** @param array<string, mixed> $donnees */
    public function enregistrerContact(Client $client, array $donnees, ?ContactClient $contact = null): void
    {
        $societeId = $this->verifierClient($client);
        if ($contact !== null) {
            abort_unless((int) $contact->societe_id === $societeId
                && (int) $contact->client_id === (int) $client->id, 404);
        }

        DB::transaction(function () use ($client, $donnees, $contact, $societeId): void {
            // Verrouiller le parent pour garantir un seul contact principal lors d'ecritures concurrentes.
            DB::table('clients')->where('societe_id', $societeId)
                ->where('id', $client->id)->lockForUpdate()->first();
            if ((bool) $donnees['est_principal']) {
                ContactClient::query()->where('client_id', $client->id)
                    ->where('est_principal', true)->update(['est_principal' => false]);
            }
            $nouveau = $contact === null;
            $element = $contact ?? new ContactClient();
            $avant = $nouveau ? null : $element->getAttributes();
            $element->fill($donnees);
            if ($nouveau) {
                $element->client_id = $client->id;
            }
            $element->save();
            $this->auditer($societeId, 'contacts_clients', (int) $element->id,
                $nouveau ? 'create' : 'update', $avant, $element->getAttributes());
        });
    }

    /** @param array<string, mixed> $donnees */
    public function enregistrerSite(Client $client, array $donnees, ?SiteClient $site = null): void
    {
        $societeId = $this->verifierClient($client);
        if ($site !== null) {
            abort_unless((int) $site->societe_id === $societeId
                && (int) $site->client_id === (int) $client->id, 404);
        }
        DB::transaction(function () use ($client, $donnees, $site, $societeId): void {
            $nouveau = $site === null;
            $element = $site ?? new SiteClient();
            $avant = $nouveau ? null : $element->getAttributes();
            $element->fill($donnees);
            if ($nouveau) {
                $element->client_id = $client->id;
            }
            $element->save();
            $this->auditer($societeId, 'sites_clients', (int) $element->id,
                $nouveau ? 'create' : 'update', $avant, $element->getAttributes());
        });
    }

    private function verifierClient(Client $client): int
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        $societe = SocieteActive::id($user);
        abort_unless((int) $client->societe_id === $societe, 404);
        return $societe;
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, string $table, int $id, string $action,
        ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe,
            'user_id' => Auth::id(),
            'table_name' => $table,
            'row_id' => $id,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
