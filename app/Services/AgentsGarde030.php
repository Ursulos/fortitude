<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Agent030;
use App\Models\User;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Agents de sécurité d'une société : fiche, validité de l'habilitation, état (actif, suspendu, sorti). Gérés par la direction. */
final class AgentsGarde030
{
    public const STATUTS = ['actif' => 'Actif', 'suspendu' => 'Suspendu', 'sorti' => 'Sorti'];
    public const HABILITATION_PROCHE_JOURS = 30;

    /** @param array{statut?: ?string, q?: ?string} $f */
    public function liste(array $f): Builder
    {
        $q = Agent030::query();
        if (! empty($f['statut'])) {
            $q->where('statut', $f['statut']);
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where('nom', 'like', $terme)->orWhere('prenom', 'like', $terme)->orWhere('matricule', 'like', $terme));
        }
        return $q->orderBy('nom')->orderBy('prenom')->orderBy('id');
    }

    /** Agents actifs dont l'habilitation expire sous 30 jours ou est déjà expirée. */
    public function habilitationsProches(): Builder
    {
        return Agent030::query()->where('statut', 'actif')->whereNotNull('habilitation_jusqu_au')
            ->where('habilitation_jusqu_au', '<=', now()->addDays(self::HABILITATION_PROCHE_JOURS)->toDateString())
            ->orderBy('habilitation_jusqu_au');
    }

    /** @param array<string, mixed> $d */
    public function creer(User $acteur, array $d): Agent030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $v = $this->normaliser($d, $societe, null);
        return DB::transaction(function () use ($acteur, $societe, $v): Agent030 {
            $a = Agent030::query()->create($v + ['statut' => 'actif', 'created_by' => $acteur->id]);
            $a->refresh();
            $this->auditer($societe, (int) $a->id, 'create', null, $a->getAttributes());
            return $a;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): Agent030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($societe, $id, $d): Agent030 {
            $a = Agent030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $v = $this->normaliser($d, $societe, $a);
            $avant = $a->getAttributes();
            $a->fill($v);
            if ($a->isDirty()) {
                $a->save();
                $this->auditer($societe, (int) $a->id, 'update', $avant, $a->getAttributes());
            }
            return $a;
        });
    }

    public function changerStatut(User $acteur, int $id, string $statut, ?string $dateSortie = null): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        if (! array_key_exists($statut, self::STATUTS)) {
            throw ValidationException::withMessages(['statut' => 'Statut inconnu.']);
        }
        DB::transaction(function () use ($societe, $id, $statut, $dateSortie): void {
            $a = Agent030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($a->statut === $statut) {
                throw ValidationException::withMessages(['statut' => 'L’agent est déjà dans cet état.']);
            }
            if ($statut !== 'actif') {
                $futures = DB::table('vacations_030')->where('societe_id', $societe)->where('agent_id', $a->id)->whereIn('statut', ['planifiee', 'en_cours'])
                    ->where('fin', '>', now()->format('Y-m-d H:i:s'))->count();
                if ($futures > 0) {
                    throw ValidationException::withMessages(['statut' => 'Réaffectez d’abord les '.$futures.' vacation(s) à venir ou en cours de cet agent.']);
                }
            }
            $sortie = null;
            if ($statut === 'sorti') {
                $sortie = $dateSortie === null || $dateSortie === '' ? now()->toDateString() : $this->date($dateSortie, 'date_sortie');
                if ($sortie < (string) $a->date_entree) {
                    throw ValidationException::withMessages(['date_sortie' => 'La sortie ne peut pas précéder l’entrée.']);
                }
            }
            $avant = $a->getAttributes();
            $a->forceFill(['statut' => $statut, 'date_sortie' => $sortie])->save();
            $this->auditer($societe, (int) $a->id, 'update', $avant, $a->getAttributes());
        });
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, int $societe, ?Agent030 $existant): array
    {
        $matricule = trim((string) ($d['matricule'] ?? ''));
        if ($matricule === '' || mb_strlen($matricule) > 30) {
            throw ValidationException::withMessages(['matricule' => 'Matricule obligatoire (30 caractères maximum).']);
        }
        $doublon = Agent030::query()->where('matricule', $matricule);
        if ($existant !== null) {
            $doublon->whereKeyNot($existant->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['matricule' => 'Ce matricule existe déjà dans cette société.']);
        }
        $nom = trim((string) ($d['nom'] ?? ''));
        $prenom = trim((string) ($d['prenom'] ?? ''));
        foreach (['nom' => $nom, 'prenom' => $prenom] as $champ => $valeur) {
            if ($valeur === '' || mb_strlen($valeur) > 100) {
                throw ValidationException::withMessages([$champ => ucfirst($champ === 'prenom' ? 'prénom' : 'nom').' obligatoire (100 caractères maximum).']);
            }
        }
        $tel = trim((string) ($d['telephone'] ?? ''));
        if ($tel !== '' && ! preg_match('/^[0-9 +().\-]{5,40}$/', $tel)) {
            throw ValidationException::withMessages(['telephone' => 'Téléphone invalide (chiffres, espaces, + ( ) . -).']);
        }
        $userId = ($d['user_id'] ?? null) === null || $d['user_id'] === '' ? null : (int) $d['user_id'];
        if ($userId !== null) {
            if (! DB::table('user_societes')->where('societe_id', $societe)->where('user_id', $userId)->exists() || ! DB::table('users')->where('id', $userId)->where('actif', 1)->exists()) {
                throw ValidationException::withMessages(['user_id' => 'Compte utilisateur introuvable dans cette société.']);
            }
            $autre = Agent030::query()->where('user_id', $userId);
            if ($existant !== null) {
                $autre->whereKeyNot($existant->id);
            }
            if ($autre->exists()) {
                throw ValidationException::withMessages(['user_id' => 'Ce compte est déjà lié à un autre agent.']);
            }
        }
        $qualification = trim((string) ($d['qualification'] ?? ''));
        $observations = trim((string) ($d['observations'] ?? ''));
        if (mb_strlen($qualification) > 200 || mb_strlen($observations) > 500) {
            throw ValidationException::withMessages([mb_strlen($qualification) > 200 ? 'qualification' : 'observations' => 'Texte trop long.']);
        }
        $entree = $this->date((string) ($d['date_entree'] ?? ''), 'date_entree');
        $habilitation = ($d['habilitation_jusqu_au'] ?? null) === null || $d['habilitation_jusqu_au'] === '' ? null : $this->date((string) $d['habilitation_jusqu_au'], 'habilitation_jusqu_au');
        return ['matricule' => $matricule, 'nom' => $nom, 'prenom' => $prenom, 'telephone' => $tel === '' ? null : $tel, 'user_id' => $userId,
            'qualification' => $qualification === '' ? null : $qualification, 'habilitation_jusqu_au' => $habilitation, 'date_entree' => $entree,
            'observations' => $observations === '' ? null : $observations];
    }

    private function date(string $date, string $champ): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([$champ => 'Date invalide (AAAA-MM-JJ).']);
        }
        return $date;
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'agents_030', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
