<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Agent030;
use App\Models\PosteGarde030;
use App\Models\User;
use App\Models\Vacation030;
use App\Support\AccesGardiennage030;
use App\Support\CalculPlanning029;
use App\Support\CalculVacations030 as Calcul;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Planning des vacations, affectation des agents et pointage.
 * Règles bloquantes : un agent ne peut avoir deux vacations (planifiées ou en cours) qui se chevauchent ; il doit être actif, présent dans la
 * société à la date de la vacation et titulaire d'une habilitation valide pour TOUTE la vacation. Règles d'alerte (affichées, non bloquantes) :
 * repos de moins de 11 h entre deux vacations, plus de 48 h dans la semaine, agent en retard ou non pointé.
 */
final class VacationsGarde030
{
    public const STATUTS = ['planifiee' => 'Planifiée', 'en_cours' => 'En cours', 'terminee' => 'Terminée', 'absente' => 'Absence', 'annulee' => 'Annulée'];
    public const MAX_JOURS_GENERATION = 62;
    public const MAX_VACATIONS_GENERATION = 500;

    // ------------------------------------------------------------------ lecture

    /** @return array<string, mixed> */
    public function semaine(string $date, ?int $posteId = null, ?int $agentId = null): array
    {
        $semaine = CalculPlanning029::semaine($date);
        $maintenant = now()->format('Y-m-d H:i:s');
        $q = Vacation030::query()->join('postes_garde_030 as p', 'p.id', '=', 'vacations_030.poste_id')
            ->join('clients as c', 'c.id', '=', 'p.client_id')
            ->leftJoin('agents_030 as a', 'a.id', '=', 'vacations_030.agent_id')
            ->whereBetween('vacations_030.debut', [$semaine['debut'].' 00:00:00', $semaine['fin'].' 23:59:59'])
            ->where('vacations_030.statut', '!=', 'annulee')
            ->select('vacations_030.*', 'p.nom as poste_nom', 'p.effectif_requis', 'c.nom as client_nom', 'a.nom as agent_nom', 'a.prenom as agent_prenom', 'a.matricule')
            ->orderBy('vacations_030.debut')->orderBy('vacations_030.id');
        if ($posteId !== null) {
            $q->where('vacations_030.poste_id', $posteId);
        }
        if ($agentId !== null) {
            $q->where('vacations_030.agent_id', $agentId);
        }
        $lignes = $q->get();
        $repos = $this->reposInsuffisants($lignes->pluck('agent_id')->filter()->unique()->all(), $semaine['debut']);
        $heures = [];
        $parPoste = [];
        $totaux = ['vacations' => 0, 'a_pourvoir' => 0, 'non_pointees' => 0, 'repos' => 0, 'absences' => 0];
        foreach ($lignes as $v) {
            $retard = $v->arrivee_le === null ? 0 : Calcul::retardMinutes((string) $v->debut, (string) $v->arrivee_le);
            $nonPointee = $v->statut === 'planifiee' && $v->agent_id !== null && Calcul::enRetard((string) $v->debut, null, $maintenant) && (string) $v->fin > $maintenant;
            $aPourvoir = $v->statut === 'planifiee' && $v->agent_id === null;
            $reposKo = isset($repos[(int) $v->id]);
            $cellule = ['id' => (int) $v->id, 'agent_id' => $v->agent_id === null ? null : (int) $v->agent_id,
                'agent' => $v->agent_id === null ? null : $v->agent_prenom.' '.$v->agent_nom, 'matricule' => $v->matricule,
                'debut' => (string) $v->debut, 'fin' => (string) $v->fin, 'heure_debut' => substr((string) $v->debut, 11, 5), 'heure_fin' => substr((string) $v->fin, 11, 5),
                'heures' => Calcul::heures((string) $v->debut, (string) $v->fin), 'statut' => $v->statut, 'retard_min' => $retard,
                'en_retard' => Calcul::enRetard((string) $v->debut, $v->arrivee_le === null ? null : (string) $v->arrivee_le), 'non_pointee' => $nonPointee,
                'a_pourvoir' => $aPourvoir, 'repos_insuffisant' => $reposKo, 'observations' => $v->observations,
                'arrivee_le' => $v->arrivee_le === null ? null : (string) $v->arrivee_le, 'depart_le' => $v->depart_le === null ? null : (string) $v->depart_le];
            $pid = (int) $v->poste_id;
            $parPoste[$pid] ??= ['poste_id' => $pid, 'nom' => $v->poste_nom, 'client' => $v->client_nom, 'effectif_requis' => (int) $v->effectif_requis,
                'jours' => array_fill_keys($semaine['jours'], []), 'a_pourvoir' => 0];
            $parPoste[$pid]['jours'][substr((string) $v->debut, 0, 10)][] = $cellule;
            $parPoste[$pid]['a_pourvoir'] += $aPourvoir ? 1 : 0;
            $totaux['vacations']++;
            $totaux['a_pourvoir'] += $aPourvoir ? 1 : 0;
            $totaux['non_pointees'] += $nonPointee ? 1 : 0;
            $totaux['repos'] += $reposKo ? 1 : 0;
            $totaux['absences'] += $v->statut === 'absente' ? 1 : 0;
            if ($v->agent_id !== null && $v->statut !== 'absente') {
                $heures[(int) $v->agent_id]['nom'] = $v->agent_prenom.' '.$v->agent_nom;
                $heures[(int) $v->agent_id]['heures'] = round(($heures[(int) $v->agent_id]['heures'] ?? 0.0) + $cellule['heures'], 2);
            }
        }
        $surcharge = array_values(array_filter($heures, static fn (array $h): bool => $h['heures'] > Calcul::HEURES_HEBDO_ALERTE));
        usort($surcharge, static fn (array $a, array $b): int => $b['heures'] <=> $a['heures']);
        return ['semaine' => $semaine, 'postes' => array_values($parPoste), 'surcharge' => $surcharge, 'totaux' => $totaux];
    }

    /** @return \Illuminate\Support\Collection<int, object> agents actifs pouvant être affectés */
    public function agentsActifs()
    {
        return Agent030::query()->where('statut', 'actif')->orderBy('nom')->orderBy('prenom')->get(['id', 'matricule', 'nom', 'prenom', 'habilitation_jusqu_au']);
    }

    public function conflitAgent(int $agentId, string $debut, string $fin, ?int $exclure = null): ?object
    {
        $q = DB::table('vacations_030')->where('agent_id', $agentId)->whereIn('statut', ['planifiee', 'en_cours'])
            ->where('debut', '<', $fin)->where('fin', '>', $debut);
        if ($exclure !== null) {
            $q->where('id', '!=', $exclure);
        }
        return $q->orderBy('debut')->first(['id', 'debut', 'fin']);
    }

    // ------------------------------------------------------------------ planification

    /** @param array<string, mixed> $d poste_id, agent_id?, jour, heure_debut, heure_fin, observations? */
    public function creer(User $acteur, array $d): Vacation030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $poste = $this->poste((int) ($d['poste_id'] ?? 0));
        $jour = $this->jour((string) ($d['jour'] ?? ''));
        $f = $this->fenetre($jour, (string) ($d['heure_debut'] ?? ''), (string) ($d['heure_fin'] ?? ''));
        $agentId = ($d['agent_id'] ?? null) === null || $d['agent_id'] === '' ? null : (int) $d['agent_id'];
        $obs = $this->texte($d['observations'] ?? null, 300, 'observations');
        return DB::transaction(function () use ($acteur, $societe, $poste, $f, $agentId, $obs): Vacation030 {
            if ($agentId !== null) {
                $this->verifierAffectation($societe, $agentId, $f['debut'], $f['fin'], null);
            }
            $v = Vacation030::query()->create(['poste_id' => $poste->id, 'agent_id' => $agentId, 'debut' => $f['debut'], 'fin' => $f['fin'],
                'statut' => 'planifiee', 'observations' => $obs, 'created_by' => $acteur->id]);
            $v->refresh();
            $this->auditer($societe, (int) $v->id, 'create', null, $v->getAttributes());
            return $v;
        });
    }

    /**
     * Génère des vacations ouvertes (« à pourvoir ») pour un poste : tous les jours de la période correspondant aux jours de semaine choisis.
     * Rejouable : on ne crée que le manque pour atteindre le nombre demandé par créneau.
     *
     * @param array<string, mixed> $d poste_id, du, au, jours (1 = lundi … 7 = dimanche), heure_debut, heure_fin, nombre?
     * @return array{creees: int, existantes: int}
     */
    public function generer(User $acteur, array $d): array
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $poste = $this->poste((int) ($d['poste_id'] ?? 0));
        $du = $this->jour((string) ($d['du'] ?? ''), false);
        $au = $this->jour((string) ($d['au'] ?? ''), false);
        if ($au < $du || CarbonImmutable::parse($du)->diffInDays(CarbonImmutable::parse($au)) >= self::MAX_JOURS_GENERATION) {
            throw ValidationException::withMessages(['au' => 'La période va de 1 à '.self::MAX_JOURS_GENERATION.' jours.']);
        }
        $jours = array_values(array_unique(array_map('intval', (array) ($d['jours'] ?? []))));
        if ($jours === [] || array_diff($jours, [1, 2, 3, 4, 5, 6, 7]) !== []) {
            throw ValidationException::withMessages(['jours' => 'Choisissez au moins un jour de la semaine.']);
        }
        $nombre = (int) ($d['nombre'] ?? $poste->effectif_requis);
        if ($nombre < 1 || $nombre > 20) {
            throw ValidationException::withMessages(['nombre' => 'Nombre d’agents par créneau entre 1 et 20.']);
        }
        $this->fenetre($du, (string) ($d['heure_debut'] ?? ''), (string) ($d['heure_fin'] ?? ''));
        return DB::transaction(function () use ($acteur, $societe, $poste, $du, $au, $jours, $nombre, $d): array {
            $creees = 0;
            $existantes = 0;
            for ($j = CarbonImmutable::parse($du); $j->toDateString() <= $au; $j = $j->addDay()) {
                if (! in_array((int) $j->isoWeekday(), $jours, true)) {
                    continue;
                }
                $f = Calcul::fenetre($j->toDateString(), (string) $d['heure_debut'].':00', (string) $d['heure_fin'].':00');
                $deja = DB::table('vacations_030')->where('societe_id', $societe)->where('poste_id', $poste->id)->where('debut', $f['debut'])->where('fin', $f['fin'])
                    ->where('statut', '!=', 'annulee')->count();
                $existantes += min($deja, $nombre);
                for ($k = $deja; $k < $nombre; $k++) {
                    if ($creees >= self::MAX_VACATIONS_GENERATION) {
                        throw ValidationException::withMessages(['au' => 'Plus de '.self::MAX_VACATIONS_GENERATION.' vacations demandées : réduisez la période.']);
                    }
                    Vacation030::query()->create(['poste_id' => $poste->id, 'agent_id' => null, 'debut' => $f['debut'], 'fin' => $f['fin'], 'statut' => 'planifiee', 'created_by' => $acteur->id]);
                    $creees++;
                }
            }
            $this->auditer($societe, (int) $poste->id, 'create', null, ['generation' => true, 'poste' => $poste->nom, 'du' => $du, 'au' => $au,
                'jours' => $jours, 'creees' => $creees, 'existantes' => $existantes], 'postes_garde_030');
            return ['creees' => $creees, 'existantes' => $existantes];
        });
    }

    public function affecter(User $acteur, int $id, ?int $agentId): Vacation030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($societe, $id, $agentId): Vacation030 {
            $v = Vacation030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($v->statut !== 'planifiee') {
                throw ValidationException::withMessages(['vacation' => 'Seule une vacation planifiée peut changer d’agent.']);
            }
            if ($agentId !== null) {
                $this->verifierAffectation($societe, $agentId, (string) $v->debut, (string) $v->fin, (int) $v->id);
            }
            if (($v->agent_id === null ? null : (int) $v->agent_id) === $agentId) {
                return $v;
            }
            $avant = $v->getAttributes();
            $v->forceFill(['agent_id' => $agentId])->save();
            $this->auditer($societe, (int) $v->id, 'update', $avant, $v->getAttributes());
            return $v;
        });
    }

    // ------------------------------------------------------------------ pointage

    public function pointerArrivee(User $acteur, int $id, ?string $instant = null): Vacation030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $instant = $this->instant($instant);
        return DB::transaction(function () use ($societe, $id, $instant): Vacation030 {
            $v = Vacation030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($v->statut !== 'planifiee' || $v->agent_id === null) {
                throw ValidationException::withMessages(['vacation' => 'Seule une vacation planifiée avec un agent affecté peut être pointée.']);
            }
            if ($instant < CarbonImmutable::parse((string) $v->debut)->subHours(Calcul::POINTAGE_AVANCE_HEURES)->format('Y-m-d H:i:s') || $instant > (string) $v->fin) {
                throw ValidationException::withMessages(['instant' => 'L’arrivée doit se situer entre '.Calcul::POINTAGE_AVANCE_HEURES.' h avant le début et la fin de la vacation.']);
            }
            $avant = $v->getAttributes();
            $v->forceFill(['arrivee_le' => $instant, 'statut' => 'en_cours'])->save();
            $this->auditer($societe, (int) $v->id, 'update', $avant, $v->getAttributes());
            return $v;
        });
    }

    public function pointerDepart(User $acteur, int $id, ?string $instant = null): Vacation030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $instant = $this->instant($instant);
        return DB::transaction(function () use ($societe, $id, $instant): Vacation030 {
            $v = Vacation030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($v->statut !== 'en_cours') {
                throw ValidationException::withMessages(['vacation' => 'Seule une vacation en cours (arrivée pointée) peut recevoir un départ.']);
            }
            if ($instant < (string) $v->arrivee_le) {
                throw ValidationException::withMessages(['instant' => 'Le départ ne peut pas précéder l’arrivée.']);
            }
            if ($instant > CarbonImmutable::parse((string) $v->fin)->addHours(12)->format('Y-m-d H:i:s')) {
                throw ValidationException::withMessages(['instant' => 'Le départ dépasse de plus de 12 h la fin prévue.']);
            }
            $avant = $v->getAttributes();
            $v->forceFill(['depart_le' => $instant, 'statut' => 'terminee'])->save();
            $this->auditer($societe, (int) $v->id, 'update', $avant, $v->getAttributes());
            return $v;
        });
    }

    /** Absence d'un agent ; avec un remplaçant, une nouvelle vacation identique lui est affectée dans la même transaction. */
    public function marquerAbsent(User $acteur, int $id, string $motif, ?int $remplacantId = null): ?Vacation030
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = $this->motif($motif);
        return DB::transaction(function () use ($acteur, $societe, $id, $motif, $remplacantId): ?Vacation030 {
            $v = Vacation030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($v->statut !== 'planifiee' || $v->agent_id === null) {
                throw ValidationException::withMessages(['vacation' => 'Seule une vacation planifiée avec un agent affecté peut être déclarée en absence.']);
            }
            if ($remplacantId !== null && $remplacantId === (int) $v->agent_id) {
                throw ValidationException::withMessages(['agent_id' => 'Le remplaçant doit être un autre agent.']);
            }
            $avant = $v->getAttributes();
            $v->forceFill(['statut' => 'absente', 'observations' => $motif])->save();
            $this->auditer($societe, (int) $v->id, 'update', $avant, $v->getAttributes());
            if ($remplacantId === null) {
                return null;
            }
            $this->verifierAffectation($societe, $remplacantId, (string) $v->debut, (string) $v->fin, null);
            $nouvelle = Vacation030::query()->create(['poste_id' => $v->poste_id, 'agent_id' => $remplacantId, 'debut' => $v->debut, 'fin' => $v->fin,
                'statut' => 'planifiee', 'observations' => 'Remplacement (vacation n°'.$v->id.')', 'created_by' => $acteur->id]);
            $nouvelle->refresh();
            $this->auditer($societe, (int) $nouvelle->id, 'create', null, $nouvelle->getAttributes());
            return $nouvelle;
        });
    }

    public function annuler(User $acteur, int $id, string $motif): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = $this->motif($motif);
        DB::transaction(function () use ($societe, $id, $motif): void {
            $v = Vacation030::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($v->statut !== 'planifiee') {
                throw ValidationException::withMessages(['vacation' => 'Seule une vacation planifiée (non commencée) peut être annulée.']);
            }
            $avant = $v->getAttributes();
            $v->forceFill(['statut' => 'annulee', 'observations' => $motif])->save();
            $this->auditer($societe, (int) $v->id, 'update', $avant, $v->getAttributes());
        });
    }

    // ------------------------------------------------------------------ interne

    /** Agent affectable à [début, fin) : actif, présent à la date, habilitation valide pendant toute la vacation, sans chevauchement. */
    private function verifierAffectation(int $societe, int $agentId, string $debut, string $fin, ?int $exclure): void
    {
        $agent = Agent030::query()->whereKey($agentId)->lockForUpdate()->first();
        if ($agent === null) {
            throw ValidationException::withMessages(['agent_id' => 'Agent introuvable dans cette société.']);
        }
        if ($agent->statut !== 'actif') {
            throw ValidationException::withMessages(['agent_id' => 'L’agent est '.($agent->statut === 'suspendu' ? 'suspendu' : 'sorti').' : affectation impossible.']);
        }
        $jourDebut = substr($debut, 0, 10);
        if ((string) $agent->date_entree > $jourDebut || ($agent->date_sortie !== null && (string) $agent->date_sortie < substr($fin, 0, 10))) {
            throw ValidationException::withMessages(['agent_id' => 'L’agent n’est pas présent dans la société à la date de cette vacation.']);
        }
        if ($agent->habilitation_jusqu_au !== null && (string) $agent->habilitation_jusqu_au < substr($fin, 0, 10)) {
            throw ValidationException::withMessages(['agent_id' => 'L’habilitation de l’agent expire le '.$agent->habilitation_jusqu_au.' : affectation impossible sur cette vacation.']);
        }
        $c = $this->conflitAgent($agentId, $debut, $fin, $exclure);
        if ($c !== null) {
            throw ValidationException::withMessages(['agent_id' => 'L’agent est déjà affecté du '.CarbonImmutable::parse((string) $c->debut)->format('d/m/Y H:i').' au '.CarbonImmutable::parse((string) $c->fin)->format('d/m/Y H:i').'.']);
        }
    }

    /** @param list<int|string> $agents @return array<int, true> identifiants de vacations précédées d'un repos insuffisant */
    private function reposInsuffisants(array $agents, string $debutSemaine): array
    {
        if ($agents === []) {
            return [];
        }
        $depuis = CarbonImmutable::parse($debutSemaine)->subDay()->format('Y-m-d H:i:s');
        $rows = Vacation030::query()->whereIn('agent_id', $agents)->whereIn('statut', ['planifiee', 'en_cours', 'terminee'])->where('debut', '>=', $depuis)
            ->orderBy('agent_id')->orderBy('debut')->get(['id', 'agent_id', 'debut', 'fin']);
        $ko = [];
        $precedent = null;
        foreach ($rows as $r) {
            if ($precedent !== null && (int) $precedent->agent_id === (int) $r->agent_id && Calcul::reposInsuffisant((string) $precedent->fin, (string) $r->debut)) {
                $ko[(int) $r->id] = true;
            }
            $precedent = $r;
        }
        return $ko;
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesGardiennage030::planifier($acteur) && (int) Auth::id() === (int) $acteur->id, 403);
    }

    private function poste(int $id): PosteGarde030
    {
        $p = PosteGarde030::query()->find($id);
        if ($p === null) {
            throw ValidationException::withMessages(['poste_id' => 'Poste introuvable dans cette société.']);
        }
        if (! $p->actif) {
            throw ValidationException::withMessages(['poste_id' => 'Ce poste est désactivé.']);
        }
        return $p;
    }

    private function jour(string $jour, bool $passeAutorise = true): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $jour);
        if ($d === false || $d->format('Y-m-d') !== $jour) {
            throw ValidationException::withMessages([$passeAutorise ? 'jour' : 'du' => 'Date invalide (AAAA-MM-JJ).']);
        }
        if ($jour < now()->subDays(31)->toDateString() || $jour > now()->addDays(366)->toDateString()) {
            throw ValidationException::withMessages([$passeAutorise ? 'jour' : 'du' => 'La date doit se situer entre 31 jours dans le passé et un an dans le futur.']);
        }
        return $jour;
    }

    /** @return array{debut: string, fin: string} */
    private function fenetre(string $jour, string $heureDebut, string $heureFin): array
    {
        foreach (['heure_debut' => $heureDebut, 'heure_fin' => $heureFin] as $champ => $h) {
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $h)) {
                throw ValidationException::withMessages([$champ => 'Heure invalide (HH:MM).']);
            }
        }
        if ($heureDebut === $heureFin) {
            throw ValidationException::withMessages(['heure_fin' => 'La fin doit différer du début (une vacation de nuit se termine le lendemain).']);
        }
        return Calcul::fenetre($jour, $heureDebut.':00', $heureFin.':00');
    }

    private function instant(?string $instant): string
    {
        $maintenant = now()->format('Y-m-d H:i:s');
        if ($instant === null || trim($instant) === '') {
            return $maintenant;
        }
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, trim($instant));
            if ($d !== false && $d->format($format) === trim($instant)) {
                $valeur = $d->format('Y-m-d H:i:s');
                if ($valeur > CarbonImmutable::now()->addMinute()->format('Y-m-d H:i:s')) {
                    throw ValidationException::withMessages(['instant' => 'Le pointage ne peut pas être dans le futur.']);
                }
                return $valeur;
            }
        }
        throw ValidationException::withMessages(['instant' => 'Date et heure invalides.']);
    }

    private function motif(string $motif): string
    {
        $motif = trim($motif);
        if (mb_strlen($motif) < 3 || mb_strlen($motif) > 300) {
            throw ValidationException::withMessages(['motif' => 'Motif obligatoire (3 à 300 caractères).']);
        }
        return $motif;
    }

    private function texte(mixed $v, int $max, string $champ): ?string
    {
        $t = trim((string) ($v ?? ''));
        if (mb_strlen($t) > $max) {
            throw ValidationException::withMessages([$champ => $max.' caractères maximum.']);
        }
        return $t === '' ? null : $t;
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres, string $table = 'vacations_030'): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => $table, 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
