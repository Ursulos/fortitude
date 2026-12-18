<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Agent030;
use App\Models\Conge034;
use App\Models\Salarie034;
use App\Models\User;
use App\Support\AccesRh034;
use App\Support\SocieteActive;
use App\Support\ValidationDates034;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dossiers du personnel d'une société. Données minimales : identité professionnelle, fonction, contrat, dates, coordonnées
 * professionnelles. Aucun salaire, aucune pièce d'identité, aucune donnée de santé ou de famille.
 */
final class SalariesRh034
{
    public const TYPES_CONTRAT = ['cdi' => 'CDI', 'cdd' => 'CDD', 'essai' => 'Période d’essai', 'stage' => 'Stage', 'prestataire' => 'Prestataire'];
    public const STATUTS = ['actif' => 'Actif', 'suspendu' => 'Suspendu', 'sorti' => 'Sorti'];
    public const ECHEANCE_PROCHE_JOURS = 30;
    public const CONGES_ANNUELS_DEFAUT = 30;

    /** @param array{statut?: ?string, type_contrat?: ?string, q?: ?string} $f */
    public function liste(array $f): Builder
    {
        $q = Salarie034::query();
        foreach (['statut', 'type_contrat'] as $champ) {
            if (! empty($f[$champ])) {
                $q->where($champ, $f[$champ]);
            }
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where('nom', 'like', $terme)->orWhere('prenom', 'like', $terme)->orWhere('matricule', 'like', $terme)->orWhere('fonction', 'like', $terme));
        }

        return $q->orderByRaw("FIELD(statut, 'actif', 'suspendu', 'sorti')")->orderBy('nom')->orderBy('prenom')->orderBy('id');
    }

    /** Contrats à durée limitée (hors CDI) arrivant à échéance sous 30 jours ou déjà échus, pour les salariés non sortis. */
    public function echeances(): Builder
    {
        return Salarie034::query()->where('statut', '!=', 'sorti')->whereNotNull('date_fin_contrat')
            ->where('date_fin_contrat', '<=', now()->addDays(self::ECHEANCE_PROCHE_JOURS)->toDateString())->orderBy('date_fin_contrat')->orderBy('nom');
    }

    /** @param array<string, mixed> $d */
    public function creer(User $acteur, array $d): Salarie034
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $v = $this->normaliser($d, $societe, null);

        return DB::transaction(function () use ($acteur, $societe, $v): Salarie034 {
            $s = Salarie034::query()->create($v + ['statut' => 'actif', 'created_by' => $acteur->id]);
            $s->refresh();
            $this->auditer($societe, (int) $s->id, 'create', null, $s->getAttributes());

            return $s;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): Salarie034
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($societe, $id, $d): Salarie034 {
            $s = Salarie034::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $v = $this->normaliser($d, $societe, $s);
            $avant = $s->getAttributes();
            $s->fill($v);
            if ($s->isDirty()) {
                $s->save();
                $this->auditer($societe, (int) $s->id, 'update', $avant, $s->getAttributes());
            }

            return $s;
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
            $s = Salarie034::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($s->statut === $statut) {
                throw ValidationException::withMessages(['statut' => 'Le salarié est déjà dans cet état.']);
            }
            $sortie = null;
            if ($statut === 'sorti') {
                $ouverts = Conge034::query()->where('salarie_id', $s->id)->where('fin', '>=', now()->toDateString())->whereIn('statut', ['demande', 'approuve'])->count();
                if ($ouverts > 0) {
                    throw ValidationException::withMessages(['statut' => 'Annulez d’abord les '.$ouverts.' congé(s) demandé(s) ou approuvé(s) à venir ou en cours.']);
                }
                $sortie = ValidationDates034::jour($dateSortie, 'date_sortie')?->format('Y-m-d') ?? now()->toDateString();
                if ($sortie < (string) $s->date_entree) {
                    throw ValidationException::withMessages(['date_sortie' => 'La sortie ne peut pas précéder l’entrée.']);
                }
            }
            $avant = $s->getAttributes();
            $s->forceFill(['statut' => $statut, 'date_sortie' => $sortie])->save();
            $this->auditer($societe, (int) $s->id, 'update', $avant, $s->getAttributes());
        });
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesRh034::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, int $societe, ?Salarie034 $existant): array
    {
        $matricule = trim((string) ($d['matricule'] ?? ''));
        if ($matricule === '' || mb_strlen($matricule) > 30) {
            throw ValidationException::withMessages(['matricule' => 'Matricule obligatoire (30 caractères maximum).']);
        }
        $doublon = Salarie034::query()->where('matricule', $matricule);
        if ($existant !== null) {
            $doublon->where('id', '!=', $existant->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['matricule' => 'Ce matricule existe déjà dans la société.']);
        }
        $texte = static function (string $champ, int $max, string $libelle) use ($d): string {
            $v = trim((string) ($d[$champ] ?? ''));
            if ($v === '' || mb_strlen($v) > $max) {
                throw ValidationException::withMessages([$champ => $libelle.' obligatoire ('.$max.' caractères maximum).']);
            }

            return $v;
        };
        $nom = $texte('nom', 100, 'Nom');
        $prenom = $texte('prenom', 100, 'Prénom');
        $fonction = $texte('fonction', 150, 'Fonction');
        $type = (string) ($d['type_contrat'] ?? '');
        if (! array_key_exists($type, self::TYPES_CONTRAT)) {
            throw ValidationException::withMessages(['type_contrat' => 'Type de contrat inconnu.']);
        }
        $entree = ValidationDates034::jour($d['date_entree'] ?? null, 'date_entree', true);
        if ($entree > CarbonImmutable::now()->addYear()) {
            throw ValidationException::withMessages(['date_entree' => 'Entrée trop lointaine (un an maximum).']);
        }
        $fin = ValidationDates034::jour($d['date_fin_contrat'] ?? null, 'date_fin_contrat');
        if ($type === 'cdi' && $fin !== null) {
            throw ValidationException::withMessages(['date_fin_contrat' => 'Un CDI n’a pas de date de fin.']);
        }
        if (in_array($type, ['cdd', 'essai', 'stage'], true) && $fin === null) {
            throw ValidationException::withMessages(['date_fin_contrat' => 'Date de fin obligatoire pour ce type de contrat.']);
        }
        if ($fin !== null && $fin < $entree) {
            throw ValidationException::withMessages(['date_fin_contrat' => 'La fin du contrat ne peut pas précéder l’entrée.']);
        }
        $telephone = trim((string) ($d['telephone'] ?? ''));
        if ($telephone !== '' && ! preg_match('/^[0-9+ ().-]{6,40}$/', $telephone)) {
            throw ValidationException::withMessages(['telephone' => 'Téléphone invalide.']);
        }
        $email = mb_strtolower(trim((string) ($d['email'] ?? '')));
        if ($email !== '' && (mb_strlen($email) > 150 || ! filter_var($email, FILTER_VALIDATE_EMAIL))) {
            throw ValidationException::withMessages(['email' => 'Adresse e-mail invalide.']);
        }
        $conges = trim((string) ($d['conges_annuels_jours'] ?? ''));
        $conges = $conges === '' ? ($existant?->conges_annuels_jours ?? self::CONGES_ANNUELS_DEFAUT) : $conges;
        if (! preg_match('/^\d{1,2}$/', (string) $conges) || (int) $conges > 60) {
            throw ValidationException::withMessages(['conges_annuels_jours' => 'Droit annuel : nombre entier de jours entre 0 et 60.']);
        }
        $observations = trim((string) ($d['observations'] ?? ''));
        if (mb_strlen($observations) > 500) {
            throw ValidationException::withMessages(['observations' => 'Observations : 500 caractères maximum.']);
        }

        return ['matricule' => $matricule, 'nom' => $nom, 'prenom' => $prenom, 'fonction' => $fonction, 'type_contrat' => $type,
            'date_entree' => $entree->format('Y-m-d'), 'date_fin_contrat' => $fin?->format('Y-m-d'),
            'telephone' => $telephone === '' ? null : $telephone, 'email' => $email === '' ? null : $email,
            'user_id' => $this->lienUtilisateur($d['user_id'] ?? null, $societe, $existant), 'agent_id' => $this->lienAgent($d['agent_id'] ?? null, $existant),
            'conges_annuels_jours' => (int) $conges, 'observations' => $observations === '' ? null : $observations];
    }

    private function lienUtilisateur(mixed $valeur, int $societe, ?Salarie034 $existant): ?int
    {
        $s = trim((string) $valeur);
        if ($s === '') {
            return null;
        }
        $id = (int) $s;
        $membre = DB::table('user_societes as us')->join('users as u', 'u.id', '=', 'us.user_id')->where('us.societe_id', $societe)->whereNull('us.mandat_id')
            ->where('u.id', $id)->where('u.actif', 1)->exists();
        if (! $membre) {
            throw ValidationException::withMessages(['user_id' => 'Compte utilisateur introuvable dans cette société.']);
        }
        $pris = Salarie034::query()->where('user_id', $id);
        if ($existant !== null) {
            $pris->where('id', '!=', $existant->id);
        }
        if ($pris->exists()) {
            throw ValidationException::withMessages(['user_id' => 'Ce compte est déjà lié à un autre salarié.']);
        }

        return $id;
    }

    private function lienAgent(mixed $valeur, ?Salarie034 $existant): ?int
    {
        $s = trim((string) $valeur);
        if ($s === '') {
            return null;
        }
        $id = (int) $s;
        if (! Agent030::query()->whereKey($id)->exists()) {
            throw ValidationException::withMessages(['agent_id' => 'Agent de sécurité introuvable dans cette société.']);
        }
        $pris = Salarie034::query()->where('agent_id', $id);
        if ($existant !== null) {
            $pris->where('id', '!=', $existant->id);
        }
        if ($pris->exists()) {
            throw ValidationException::withMessages(['agent_id' => 'Cet agent est déjà lié à un autre salarié.']);
        }

        return $id;
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'salaries_034', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
