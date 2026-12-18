<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\SortieVehicule033;
use App\Models\User;
use App\Models\Vehicule033;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Flotte de véhicules d'une société : fiche, kilométrage, échéances (assurance, visite technique, entretien), état.
 * Gérée par la direction ; un véhicule retiré ou en maintenance ne peut pas sortir.
 */
final class VehiculesGarde033
{
    public const TYPES = ['patrouille' => 'Patrouille et rondes', 'intervention' => 'Intervention rapide', 'transport' => 'Transport sécurisé',
        'remorquage' => 'Assistance et remorquage', 'liaison' => 'Liaison et service', 'autre' => 'Autre'];
    public const STATUTS = ['actif' => 'Actif', 'maintenance' => 'En maintenance', 'retire' => 'Retiré'];
    public const ECHEANCE_PROCHE_JOURS = 30;
    public const ENTRETIEN_PROCHE_KM = 1000;
    public const KM_MAX = 2000000;

    /** @param array{statut?: ?string, type?: ?string, q?: ?string} $f */
    public function liste(array $f): Builder
    {
        $q = Vehicule033::query()->select('vehicules_033.*')
            ->selectRaw("EXISTS(SELECT 1 FROM sorties_vehicule_033 s WHERE s.vehicule_id = vehicules_033.id AND s.statut = 'en_cours') AS en_mission");
        foreach (['statut', 'type'] as $champ) {
            if (! empty($f[$champ])) {
                $q->where($champ, $f[$champ]);
            }
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where('immatriculation', 'like', $terme)->orWhere('libelle', 'like', $terme));
        }

        return $q->orderByRaw("FIELD(statut, 'actif', 'maintenance', 'retire')")->orderBy('libelle')->orderBy('id');
    }

    /** @return list<array{code:string, libelle:string, niveau:string, detail:string}> alertes d'échéance d'un véhicule non retiré */
    public function alertes(Vehicule033 $v, ?CarbonImmutable $ref = null): array
    {
        if ($v->statut === 'retire') {
            return [];
        }
        $aujourdhui = ($ref ?? CarbonImmutable::now())->startOfDay();
        $limite = $aujourdhui->addDays(self::ECHEANCE_PROCHE_JOURS);
        $sortie = [];
        foreach (['assurance_jusqu_au' => ['assurance', 'Assurance'], 'visite_technique_jusqu_au' => ['visite', 'Visite technique'], 'entretien_prevu_le' => ['entretien', 'Entretien']] as $champ => [$code, $libelle]) {
            $date = $v->{$champ};
            if ($date === null) {
                continue;
            }
            $d = CarbonImmutable::parse((string) $date)->startOfDay();
            if ($d < $aujourdhui) {
                $sortie[] = ['code' => $code, 'libelle' => $libelle, 'niveau' => 'expiree', 'detail' => 'échue depuis le '.$d->format('d/m/Y')];
            } elseif ($d <= $limite) {
                $sortie[] = ['code' => $code, 'libelle' => $libelle, 'niveau' => 'proche', 'detail' => 'échéance le '.$d->format('d/m/Y')];
            }
        }
        if ($v->entretien_prevu_km !== null) {
            $reste = (int) $v->entretien_prevu_km - (int) $v->kilometrage;
            if ($reste <= 0) {
                $sortie[] = ['code' => 'entretien_km', 'libelle' => 'Entretien (kilométrage)', 'niveau' => 'expiree', 'detail' => 'seuil de '.number_format((int) $v->entretien_prevu_km, 0, ',', ' ').' km dépassé'];
            } elseif ($reste <= self::ENTRETIEN_PROCHE_KM) {
                $sortie[] = ['code' => 'entretien_km', 'libelle' => 'Entretien (kilométrage)', 'niveau' => 'proche', 'detail' => 'dans '.number_format($reste, 0, ',', ' ').' km'];
            }
        }

        return $sortie;
    }

    /** @return list<array{vehicule: Vehicule033, alertes: list<array{code:string, libelle:string, niveau:string, detail:string}>}> */
    public function vehiculesAvecAlertes(): array
    {
        $sortie = [];
        foreach (Vehicule033::query()->where('statut', '!=', 'retire')->orderBy('libelle')->get() as $v) {
            $alertes = $this->alertes($v);
            if ($alertes !== []) {
                $sortie[] = ['vehicule' => $v, 'alertes' => $alertes];
            }
        }

        return $sortie;
    }

    /** @return array{total:int, actifs:int, en_mission:int, maintenance:int, alertes:int, km_mois:int} */
    public function indicateurs(): array
    {
        $debutMois = CarbonImmutable::now()->startOfMonth()->format('Y-m-d H:i:s');
        $km = SortieVehicule033::query()->where('statut', 'terminee')->where('retour_le', '>=', $debutMois)
            ->selectRaw('COALESCE(SUM(km_retour - km_depart), 0) AS km')->value('km');

        return [
            'total' => Vehicule033::query()->where('statut', '!=', 'retire')->count(),
            'actifs' => Vehicule033::query()->where('statut', 'actif')->count(),
            'en_mission' => SortieVehicule033::query()->where('statut', 'en_cours')->count(),
            'maintenance' => Vehicule033::query()->where('statut', 'maintenance')->count(),
            'alertes' => count($this->vehiculesAvecAlertes()),
            'km_mois' => (int) $km,
        ];
    }

    /** @param array<string, mixed> $d */
    public function creer(User $acteur, array $d): Vehicule033
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $v = $this->normaliser($d, null);

        return DB::transaction(function () use ($acteur, $societe, $v): Vehicule033 {
            $veh = Vehicule033::query()->create($v + ['statut' => 'actif', 'created_by' => $acteur->id]);
            $veh->refresh();
            $this->auditer($societe, (int) $veh->id, 'create', null, $veh->getAttributes());

            return $veh;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): Vehicule033
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($societe, $id, $d): Vehicule033 {
            $veh = Vehicule033::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            $v = $this->normaliser($d, $veh);
            if ((int) $v['kilometrage'] !== (int) $veh->kilometrage && $this->sortieEnCours((int) $veh->id)) {
                throw ValidationException::withMessages(['kilometrage' => 'Une sortie est en cours : le kilométrage se corrige après son retour.']);
            }
            $avant = $veh->getAttributes();
            $veh->fill($v);
            if ($veh->isDirty()) {
                $veh->save();
                $this->auditer($societe, (int) $veh->id, 'update', $avant, $veh->getAttributes());
            }

            return $veh;
        });
    }

    public function changerStatut(User $acteur, int $id, string $statut): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        if (! array_key_exists($statut, self::STATUTS)) {
            throw ValidationException::withMessages(['statut' => 'Statut inconnu.']);
        }
        DB::transaction(function () use ($societe, $id, $statut): void {
            $veh = Vehicule033::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($veh->statut === $statut) {
                throw ValidationException::withMessages(['statut' => 'Le véhicule est déjà dans cet état.']);
            }
            if ($statut !== 'actif' && $this->sortieEnCours((int) $veh->id)) {
                throw ValidationException::withMessages(['statut' => 'Terminez ou annulez d’abord la sortie en cours de ce véhicule.']);
            }
            $avant = $veh->getAttributes();
            $veh->forceFill(['statut' => $statut])->save();
            $this->auditer($societe, (int) $veh->id, 'update', $avant, $veh->getAttributes());
        });
    }

    private function sortieEnCours(int $vehiculeId): bool
    {
        return SortieVehicule033::query()->where('vehicule_id', $vehiculeId)->where('statut', 'en_cours')->exists();
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::gerer($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, ?Vehicule033 $existant): array
    {
        $immat = mb_strtoupper(trim((string) ($d['immatriculation'] ?? '')));
        if (! preg_match('/^[A-Z0-9][A-Z0-9 -]{1,18}[A-Z0-9]$/', $immat)) {
            throw ValidationException::withMessages(['immatriculation' => 'Immatriculation obligatoire : 3 à 20 caractères (lettres, chiffres, espace ou tiret).']);
        }
        $doublon = Vehicule033::query()->where('immatriculation', $immat);
        if ($existant !== null) {
            $doublon->where('id', '!=', $existant->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['immatriculation' => 'Cette immatriculation existe déjà dans la société.']);
        }
        $libelle = trim((string) ($d['libelle'] ?? ''));
        if ($libelle === '' || mb_strlen($libelle) > 100) {
            throw ValidationException::withMessages(['libelle' => 'Libellé obligatoire (100 caractères maximum).']);
        }
        $type = (string) ($d['type'] ?? '');
        if (! array_key_exists($type, self::TYPES)) {
            throw ValidationException::withMessages(['type' => 'Type de véhicule inconnu.']);
        }
        $km = $this->entier($d['kilometrage'] ?? ($existant?->kilometrage ?? 0), 'kilometrage', true);
        $kmEntretien = $this->entier($d['entretien_prevu_km'] ?? null, 'entretien_prevu_km', false);
        $observations = trim((string) ($d['observations'] ?? ''));
        if (mb_strlen($observations) > 500) {
            throw ValidationException::withMessages(['observations' => 'Observations : 500 caractères maximum.']);
        }

        return ['immatriculation' => $immat, 'libelle' => $libelle, 'type' => $type, 'kilometrage' => $km,
            'assurance_jusqu_au' => $this->date($d['assurance_jusqu_au'] ?? null, 'assurance_jusqu_au'),
            'visite_technique_jusqu_au' => $this->date($d['visite_technique_jusqu_au'] ?? null, 'visite_technique_jusqu_au'),
            'entretien_prevu_le' => $this->date($d['entretien_prevu_le'] ?? null, 'entretien_prevu_le'),
            'entretien_prevu_km' => $kmEntretien, 'observations' => $observations === '' ? null : $observations];
    }

    private function entier(mixed $valeur, string $champ, bool $obligatoire): ?int
    {
        $s = trim((string) $valeur);
        if ($s === '') {
            if ($obligatoire) {
                throw ValidationException::withMessages([$champ => 'Valeur obligatoire.']);
            }

            return null;
        }
        if (! preg_match('/^\d{1,7}$/', $s) || (int) $s > self::KM_MAX) {
            throw ValidationException::withMessages([$champ => 'Nombre entier de kilomètres attendu (0 à '.number_format(self::KM_MAX, 0, ',', ' ').').']);
        }

        return (int) $s;
    }

    private function date(mixed $valeur, string $champ): ?string
    {
        $s = trim((string) $valeur);
        if ($s === '') {
            return null;
        }
        try {
            $d = CarbonImmutable::createFromFormat('!Y-m-d', $s);
        } catch (\Throwable) {
            $d = false;
        }
        if (! $d instanceof CarbonImmutable || $d->format('Y-m-d') !== $s || $d->year < 2000 || $d->year > 2100) {
            throw ValidationException::withMessages([$champ => 'Date invalide (format AAAA-MM-JJ).']);
        }

        return $s;
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'vehicules_033', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
