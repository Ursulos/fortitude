<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Agent030;
use App\Models\Incident031;
use App\Models\PosteGarde030;
use App\Models\SortieVehicule033;
use App\Models\User;
use App\Models\Vehicule033;
use App\Support\AccesGardiennage030;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Journal des sorties de véhicules. Démarrer, terminer, annuler : direction et stock (comme le planning).
 * Règles : véhicule actif, assurance et visite technique en cours de validité, conducteur actif, une seule sortie ouverte
 * par véhicule et par conducteur, kilométrage cohérent (jamais en dessous du dernier relevé).
 */
final class SortiesVehicules033
{
    public const MOTIFS = VehiculesGarde033::TYPES;
    public const STATUTS = ['en_cours' => 'En cours', 'terminee' => 'Terminée', 'annulee' => 'Annulée'];
    public const DEPART_MAX_HEURES = 48;
    public const KM_SORTIE_MAX = 3000;

    /** @param array{statut?: ?string, vehicule_id?: mixed, du?: ?string, au?: ?string} $f */
    public function liste(array $f): Builder
    {
        $t = 'sorties_vehicule_033';
        $q = SortieVehicule033::query()->join('vehicules_033 as v', 'v.id', '=', $t.'.vehicule_id')
            ->leftJoin('agents_030 as a', 'a.id', '=', $t.'.agent_id')->leftJoin('postes_garde_030 as p', 'p.id', '=', $t.'.poste_id')
            ->select($t.'.*', 'v.immatriculation', 'v.libelle as vehicule_libelle', 'a.nom as agent_nom', 'a.prenom as agent_prenom', 'p.nom as poste_nom');
        if (! empty($f['statut'])) {
            $q->where($t.'.statut', $f['statut']);
        }
        if (! empty($f['vehicule_id'])) {
            $q->where($t.'.vehicule_id', (int) $f['vehicule_id']);
        }
        if (! empty($f['du'])) {
            $q->where($t.'.depart_le', '>=', $f['du'].' 00:00:00');
        }
        if (! empty($f['au'])) {
            $q->where($t.'.depart_le', '<=', $f['au'].' 23:59:59');
        }

        return $q->orderByRaw("($t.statut = 'en_cours') DESC")->orderByDesc($t.'.depart_le')->orderByDesc($t.'.id');
    }

    /** @param array<string, mixed> $d vehicule_id, agent_id, motif, objet, depart_le?, km_depart?, poste_id?, incident_id? */
    public function demarrer(User $acteur, array $d): SortieVehicule033
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($acteur, $societe, $d): SortieVehicule033 {
            $v = Vehicule033::query()->whereKey((int) ($d['vehicule_id'] ?? 0))->lockForUpdate()->first();
            if ($v === null) {
                throw ValidationException::withMessages(['vehicule_id' => 'Véhicule introuvable dans cette société.']);
            }
            if ($v->statut !== 'actif') {
                throw ValidationException::withMessages(['vehicule_id' => 'Ce véhicule est '.($v->statut === 'maintenance' ? 'en maintenance' : 'retiré').' : sortie impossible.']);
            }
            $aujourdhui = now()->toDateString();
            foreach (['assurance_jusqu_au' => 'Assurance', 'visite_technique_jusqu_au' => 'Visite technique'] as $champ => $libelle) {
                if ($v->{$champ} !== null && (string) $v->{$champ} < $aujourdhui) {
                    throw ValidationException::withMessages(['vehicule_id' => $libelle.' échue depuis le '.CarbonImmutable::parse((string) $v->{$champ})->format('d/m/Y').' : sortie refusée.']);
                }
            }
            if (SortieVehicule033::query()->where('vehicule_id', $v->id)->where('statut', 'en_cours')->exists()) {
                throw ValidationException::withMessages(['vehicule_id' => 'Ce véhicule a déjà une sortie en cours.']);
            }
            $agent = Agent030::query()->whereKey((int) ($d['agent_id'] ?? 0))->lockForUpdate()->first();
            if ($agent === null) {
                throw ValidationException::withMessages(['agent_id' => 'Conducteur obligatoire (agent de cette société).']);
            }
            if ($agent->statut !== 'actif') {
                throw ValidationException::withMessages(['agent_id' => 'Ce conducteur n’est pas actif.']);
            }
            if (SortieVehicule033::query()->where('agent_id', $agent->id)->where('statut', 'en_cours')->exists()) {
                throw ValidationException::withMessages(['agent_id' => 'Ce conducteur a déjà une sortie en cours.']);
            }
            $motif = (string) ($d['motif'] ?? '');
            if (! array_key_exists($motif, self::MOTIFS)) {
                throw ValidationException::withMessages(['motif' => 'Motif inconnu.']);
            }
            $objet = trim((string) ($d['objet'] ?? ''));
            if (mb_strlen($objet) < 3 || mb_strlen($objet) > 200) {
                throw ValidationException::withMessages(['objet' => 'Objet de la sortie obligatoire (3 à 200 caractères).']);
            }
            $posteId = $this->identifiant($d['poste_id'] ?? null);
            if ($posteId !== null && ! PosteGarde030::query()->whereKey($posteId)->exists()) {
                throw ValidationException::withMessages(['poste_id' => 'Poste introuvable dans cette société.']);
            }
            $incidentId = $this->identifiant($d['incident_id'] ?? null);
            if ($incidentId !== null && ! Incident031::query()->whereKey($incidentId)->exists()) {
                throw ValidationException::withMessages(['incident_id' => 'Incident introuvable dans cette société.']);
            }
            $depart = $this->dateHeure($d['depart_le'] ?? null, 'depart_le') ?? CarbonImmutable::now()->format('Y-m-d H:i:s');
            if ($depart > CarbonImmutable::now()->addMinutes(5)->format('Y-m-d H:i:s')) {
                throw ValidationException::withMessages(['depart_le' => 'Le départ ne peut pas être dans le futur.']);
            }
            if ($depart < CarbonImmutable::now()->subHours(self::DEPART_MAX_HEURES)->format('Y-m-d H:i:s')) {
                throw ValidationException::withMessages(['depart_le' => 'Un départ de plus de '.self::DEPART_MAX_HEURES.' heures ne se saisit plus.']);
            }
            $kmDepart = $this->entier($d['km_depart'] ?? null, 'km_depart') ?? (int) $v->kilometrage;
            if ($kmDepart < (int) $v->kilometrage) {
                throw ValidationException::withMessages(['km_depart' => 'Le kilométrage de départ ne peut pas être inférieur au dernier relevé ('.number_format((int) $v->kilometrage, 0, ',', ' ').' km).']);
            }
            if ($kmDepart > VehiculesGarde033::KM_MAX) {
                throw ValidationException::withMessages(['km_depart' => 'Kilométrage hors limites.']);
            }
            try {
                $s = SortieVehicule033::query()->create(['vehicule_id' => $v->id, 'agent_id' => $agent->id, 'poste_id' => $posteId, 'incident_id' => $incidentId,
                    'motif' => $motif, 'objet' => $objet, 'depart_le' => $depart, 'km_depart' => $kmDepart, 'statut' => 'en_cours', 'ouverte' => 1, 'created_by' => $acteur->id]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['vehicule_id' => 'Une sortie est déjà en cours pour ce véhicule ou ce conducteur.']);
            }
            $s->refresh();
            $this->auditer($societe, (int) $s->id, 'create', null, $s->getAttributes());

            return $s;
        });
    }

    /** @param array<string, mixed> $d km_retour (obligatoire), retour_le?, observations? */
    public function terminer(User $acteur, int $id, array $d): SortieVehicule033
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);

        return DB::transaction(function () use ($societe, $id, $d): SortieVehicule033 {
            $s = SortieVehicule033::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($s->statut !== 'en_cours') {
                throw ValidationException::withMessages(['statut' => 'Cette sortie n’est plus en cours.']);
            }
            $v = Vehicule033::query()->whereKey($s->vehicule_id)->lockForUpdate()->firstOrFail();
            $retour = $this->dateHeure($d['retour_le'] ?? null, 'retour_le') ?? CarbonImmutable::now()->format('Y-m-d H:i:s');
            if ($retour < (string) $s->depart_le) {
                throw ValidationException::withMessages(['retour_le' => 'Le retour ne peut pas précéder le départ.']);
            }
            if ($retour > CarbonImmutable::now()->addMinutes(5)->format('Y-m-d H:i:s')) {
                throw ValidationException::withMessages(['retour_le' => 'Le retour ne peut pas être dans le futur.']);
            }
            $kmRetour = $this->entier($d['km_retour'] ?? null, 'km_retour');
            if ($kmRetour === null) {
                throw ValidationException::withMessages(['km_retour' => 'Kilométrage de retour obligatoire.']);
            }
            if ($kmRetour < (int) $s->km_depart) {
                throw ValidationException::withMessages(['km_retour' => 'Le kilométrage de retour ne peut pas être inférieur au départ ('.number_format((int) $s->km_depart, 0, ',', ' ').' km).']);
            }
            if ($kmRetour - (int) $s->km_depart > self::KM_SORTIE_MAX || $kmRetour > VehiculesGarde033::KM_MAX) {
                throw ValidationException::withMessages(['km_retour' => 'Distance incohérente (plus de '.number_format(self::KM_SORTIE_MAX, 0, ',', ' ').' km pour une sortie) : vérifiez la saisie.']);
            }
            $obs = trim((string) ($d['observations'] ?? ''));
            if (mb_strlen($obs) > 300) {
                throw ValidationException::withMessages(['observations' => 'Observations : 300 caractères maximum.']);
            }
            $avant = $s->getAttributes();
            $s->forceFill(['statut' => 'terminee', 'ouverte' => null, 'retour_le' => $retour, 'km_retour' => $kmRetour, 'observations' => $obs === '' ? $s->observations : $obs])->save();
            $v->forceFill(['kilometrage' => max((int) $v->kilometrage, $kmRetour)])->save();
            $this->auditer($societe, (int) $s->id, 'update', $avant, $s->getAttributes());

            return $s;
        });
    }

    public function annuler(User $acteur, int $id, ?string $motif): SortieVehicule033
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = trim((string) $motif);
        if (mb_strlen($motif) < 3 || mb_strlen($motif) > 300) {
            throw ValidationException::withMessages(['motif_annulation' => 'Motif d’annulation obligatoire (3 à 300 caractères).']);
        }

        return DB::transaction(function () use ($societe, $id, $motif): SortieVehicule033 {
            $s = SortieVehicule033::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($s->statut !== 'en_cours') {
                throw ValidationException::withMessages(['statut' => 'Seule une sortie en cours peut être annulée.']);
            }
            $avant = $s->getAttributes();
            $s->forceFill(['statut' => 'annulee', 'ouverte' => null, 'observations' => 'Annulée : '.$motif])->save();
            $this->auditer($societe, (int) $s->id, 'update', $avant, $s->getAttributes());

            return $s;
        });
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::planifier($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    private function identifiant(mixed $v): ?int
    {
        $s = trim((string) $v);

        return $s === '' ? null : (int) $s;
    }

    private function entier(mixed $v, string $champ): ?int
    {
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        if (! preg_match('/^\d{1,7}$/', $s)) {
            throw ValidationException::withMessages([$champ => 'Nombre entier de kilomètres attendu.']);
        }

        return (int) $s;
    }

    private function dateHeure(mixed $v, string $champ): ?string
    {
        $s = trim((string) $v);
        if ($s === '') {
            return null;
        }
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            try {
                $d = CarbonImmutable::createFromFormat('!'.$format, $s);
            } catch (\Throwable) {
                continue;
            }
            if ($d instanceof CarbonImmutable && $d->format($format) === $s) {
                return $d->format('Y-m-d H:i:s');
            }
        }
        throw ValidationException::withMessages([$champ => 'Date et heure invalides.']);
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => 'sorties_vehicule_033', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
