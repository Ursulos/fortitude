<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\PosteGarde030;
use App\Models\User;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Postes de garde chez les clients : site, contrat, consignes, effectif requis. Gérés par la direction. */
final class PostesGarde030
{
    public const TYPES = ['gardiennage' => 'Gardiennage', 'accueil' => 'Accueil / contrôle d’accès', 'incendie' => 'Sécurité incendie', 'ronde' => 'Rondes', 'autre' => 'Autre'];

    /** @param array{actif?: mixed, client_id?: mixed, q?: ?string} $f */
    public function liste(array $f): Builder
    {
        $t = 'postes_garde_030';
        $q = PosteGarde030::query()
            ->join('clients as c', static fn ($j) => $j->on('c.id', '=', $t.'.client_id')->on('c.societe_id', '=', $t.'.societe_id'))
            ->leftJoin('sites_clients as s', static fn ($j) => $j->on('s.id', '=', $t.'.site_client_id')->on('s.societe_id', '=', $t.'.societe_id'))
            ->select($t.'.*', 'c.nom as client_nom', 's.nom as site_nom',
                DB::raw("(SELECT COUNT(*) FROM vacations_030 v WHERE v.poste_id = $t.id AND v.statut = 'planifiee' AND v.debut >= '".now()->format('Y-m-d H:i:s')."') AS vacations_a_venir"));
        if (($f['actif'] ?? '') !== '' && ($f['actif'] ?? null) !== null) {
            $q->where($t.'.actif', (int) $f['actif']);
        }
        if (! empty($f['client_id'])) {
            $q->where($t.'.client_id', (int) $f['client_id']);
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where($t.'.nom', 'like', $terme)->orWhere('c.nom', 'like', $terme));
        }
        return $q->orderBy('c.nom')->orderBy($t.'.nom');
    }

    /** @param array<string, mixed> $d */
    public function creer(User $acteur, array $d): PosteGarde030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $v = $this->normaliser($d, $societe, null);
        return DB::transaction(function () use ($acteur, $societe, $v): PosteGarde030 {
            $p = PosteGarde030::query()->create($v + ['actif' => 1, 'created_by' => $acteur->id]);
            $p->refresh();
            $this->auditer($societe, (int) $p->id, 'create', null, $p->getAttributes());
            return $p;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): PosteGarde030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($societe, $id, $d): PosteGarde030 {
            $p = PosteGarde030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (($d['client_id'] ?? $p->client_id) !== null && (int) ($d['client_id'] ?? $p->client_id) !== (int) $p->client_id) {
                throw ValidationException::withMessages(['client_id' => 'Le client d’un poste ne se modifie pas : créez un autre poste.']);
            }
            $v = $this->normaliser($d + ['client_id' => $p->client_id], $societe, $p);
            $avant = $p->getAttributes();
            $p->fill($v);
            if ($p->isDirty()) {
                $p->save();
                $this->auditer($societe, (int) $p->id, 'update', $avant, $p->getAttributes());
            }
            return $p;
        });
    }

    public function basculer(User $acteur, int $id, bool $actif): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($societe, $id, $actif): void {
            $p = PosteGarde030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ((bool) $p->actif === $actif) {
                return;
            }
            if (! $actif) {
                $n = DB::table('vacations_030')->where('societe_id', $societe)->where('poste_id', $p->id)->where('statut', 'planifiee')->where('debut', '>=', now()->format('Y-m-d H:i:s'))->count();
                if ($n > 0) {
                    throw ValidationException::withMessages(['poste' => 'Annulez d’abord les '.$n.' vacation(s) planifiée(s) à venir de ce poste.']);
                }
            }
            $avant = $p->getAttributes();
            $p->forceFill(['actif' => $actif ? 1 : 0])->save();
            $this->auditer($societe, (int) $p->id, 'update', $avant, $p->getAttributes());
        });
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, int $societe, ?PosteGarde030 $existant): array
    {
        $client = ($d['client_id'] ?? null) === null || $d['client_id'] === '' ? null : (int) $d['client_id'];
        if ($client === null || ! DB::table('clients')->where('societe_id', $societe)->where('id', $client)->exists()) {
            throw ValidationException::withMessages(['client_id' => 'Client obligatoire et appartenant à cette société.']);
        }
        $site = ($d['site_client_id'] ?? null) === null || $d['site_client_id'] === '' ? null : (int) $d['site_client_id'];
        if ($site !== null && ! DB::table('sites_clients')->where('societe_id', $societe)->where('client_id', $client)->where('id', $site)->exists()) {
            throw ValidationException::withMessages(['site_client_id' => 'Le site ne correspond pas au client.']);
        }
        $contrat = ($d['contrat_id'] ?? null) === null || $d['contrat_id'] === '' ? null : (int) $d['contrat_id'];
        if ($contrat !== null && ! DB::table('contrats_clients')->where('societe_id', $societe)->where('client_id', $client)->where('id', $contrat)->exists()) {
            throw ValidationException::withMessages(['contrat_id' => 'Le contrat ne correspond pas au client.']);
        }
        $nom = trim((string) ($d['nom'] ?? ''));
        if ($nom === '' || mb_strlen($nom) > 150) {
            throw ValidationException::withMessages(['nom' => 'Nom du poste obligatoire (150 caractères maximum).']);
        }
        $doublon = PosteGarde030::query()->where('client_id', $client)->where('nom', $nom);
        if ($existant !== null) {
            $doublon->whereKeyNot($existant->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['nom' => 'Ce client a déjà un poste portant ce nom.']);
        }
        $type = (string) ($d['type'] ?? 'gardiennage');
        if (! array_key_exists($type, self::TYPES)) {
            throw ValidationException::withMessages(['type' => 'Type de poste inconnu.']);
        }
        $effectif = (int) ($d['effectif_requis'] ?? 1);
        if ($effectif < 1 || $effectif > 50) {
            throw ValidationException::withMessages(['effectif_requis' => 'Effectif requis entre 1 et 50.']);
        }
        $consignes = trim((string) ($d['consignes'] ?? ''));
        if (mb_strlen($consignes) > 5000) {
            throw ValidationException::withMessages(['consignes' => '5000 caractères maximum.']);
        }
        return ['client_id' => $client, 'site_client_id' => $site, 'contrat_id' => $contrat, 'nom' => $nom, 'type' => $type,
            'consignes' => $consignes === '' ? null : $consignes, 'effectif_requis' => $effectif];
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'postes_garde_030', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
