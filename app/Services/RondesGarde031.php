<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Agent030;
use App\Models\ExecutionRonde031;
use App\Models\PosteGarde030;
use App\Models\Ronde031;
use App\Models\User;
use App\Models\Vacation030;
use App\Support\AccesGardiennage030;
use App\Support\CalculRondes031 as Calcul;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rondes : parcours à points de contrôle, fréquence attendue, exécutions saisies avec leurs contrôles, taux de réalisation.
 * Gérer les rondes : direction. Saisir une ronde réalisée : direction et stock. Une ronde saisie doit se situer pendant la présence
 * pointée de l'agent (vacation en cours ou terminée du même poste) : on ne peut pas déclarer une ronde faite par un agent absent.
 */
final class RondesGarde031
{
    public const RESULTATS = ['ok' => 'Conforme', 'anomalie' => 'Anomalie', 'non_visite' => 'Non visité'];
    public const MAX_POINTS = 50;
    public const DUREE_MAX_MIN = 480;
    public const ANCIENNETE_MAX_JOURS = 45;

    // ------------------------------------------------------------------ lecture

    /** @param array{poste_id?: mixed, actif?: mixed} $f */
    public function liste(array $f): Builder
    {
        $t = 'rondes_031';
        $q = Ronde031::query()->join('postes_garde_030 as p', 'p.id', '=', $t.'.poste_id')->join('clients as c', 'c.id', '=', 'p.client_id')
            ->select($t.'.*', 'p.nom as poste_nom', 'c.nom as client_nom',
                DB::raw("(SELECT COUNT(*) FROM points_ronde_031 x WHERE x.ronde_id = $t.id AND x.actif = 1) AS nb_points"),
                DB::raw("(SELECT MAX(e.debut) FROM executions_ronde_031 e WHERE e.ronde_id = $t.id) AS derniere_execution"));
        if (! empty($f['poste_id'])) {
            $q->where($t.'.poste_id', (int) $f['poste_id']);
        }
        if (($f['actif'] ?? '') !== '' && ($f['actif'] ?? null) !== null) {
            $q->where($t.'.actif', (int) $f['actif']);
        }
        return $q->orderBy('p.nom')->orderBy($t.'.nom');
    }

    /** @return list<object> */
    public function points(int $rondeId, bool $actifsSeulement = true): array
    {
        $q = DB::table('points_ronde_031')->where('societe_id', SocieteActive::id(Auth::user()))->where('ronde_id', $rondeId)->orderBy('ordre')->orderBy('id');
        if ($actifsSeulement) {
            $q->where('actif', 1);
        }
        return $q->get(['id', 'ordre', 'libelle', 'repere', 'actif'])->all();
    }

    /** Points actifs d'une ronde, une ligne « libellé | repère » par point (zone de saisie du formulaire). */
    public function pointsTexte(int $rondeId): string
    {
        return implode("\n", array_map(static fn ($p): string => $p->libelle.($p->repere !== null ? ' | '.$p->repere : ''), $this->points($rondeId)));
    }

    // ------------------------------------------------------------------ gestion des rondes

    /** @param array<string, mixed> $d poste_id, nom, consignes?, frequence_min?, points (une ligne « libellé | repère » par point) */
    public function creer(User $acteur, array $d): Ronde031
    {
        $this->exiger($acteur, 'gerer');
        $societe = SocieteActive::id($acteur);
        $v = $this->normaliser($d, null);
        $points = $this->parserPoints((string) ($d['points'] ?? ''));
        return DB::transaction(function () use ($acteur, $societe, $v, $points): Ronde031 {
            $r = Ronde031::query()->create($v + ['actif' => 1, 'created_by' => $acteur->id]);
            $r->refresh();
            $this->synchroniserPoints($societe, (int) $r->id, $points);
            $this->auditer($societe, 'rondes_031', (int) $r->id, 'create', null, $r->getAttributes() + ['points' => count($points)]);
            return $r;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): Ronde031
    {
        $this->exiger($acteur, 'gerer');
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($societe, $id, $d): Ronde031 {
            $r = Ronde031::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (($d['poste_id'] ?? $r->poste_id) !== null && (int) ($d['poste_id'] ?? $r->poste_id) !== (int) $r->poste_id) {
                throw ValidationException::withMessages(['poste_id' => 'Le poste d’une ronde ne se modifie pas : créez une autre ronde.']);
            }
            $v = $this->normaliser($d + ['poste_id' => $r->poste_id], $r);
            $points = $this->parserPoints((string) ($d['points'] ?? ''));
            $avant = $r->getAttributes();
            $r->fill($v);
            if ($r->isDirty()) {
                $r->save();
            }
            $changePoints = $this->synchroniserPoints($societe, (int) $r->id, $points);
            if ($r->wasChanged() || $changePoints) {
                $this->auditer($societe, 'rondes_031', (int) $r->id, 'update', $avant, $r->getAttributes() + ['points' => count($points)]);
            }
            return $r;
        });
    }

    public function basculer(User $acteur, int $id, bool $actif): void
    {
        $this->exiger($acteur, 'gerer');
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($societe, $id, $actif): void {
            $r = Ronde031::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ((bool) $r->actif === $actif) {
                return;
            }
            $avant = $r->getAttributes();
            $r->forceFill(['actif' => $actif ? 1 : 0])->save();
            $this->auditer($societe, 'rondes_031', (int) $r->id, 'update', $avant, $r->getAttributes());
        });
    }

    // ------------------------------------------------------------------ saisie d'une ronde réalisée

    /**
     * @param array<string, mixed> $d vacation_id?, agent_id?, debut, fin, observations?, controles : [point_id => {resultat, note?, heure?}]
     */
    public function saisir(User $acteur, int $rondeId, array $d): ExecutionRonde031
    {
        $this->exiger($acteur, 'planifier');
        $societe = SocieteActive::id($acteur);
        Ronde031::query()->findOrFail($rondeId); // 404 d'abord : une ronde d'une autre société n'existe pas
        $debut = $this->dateHeure((string) ($d['debut'] ?? ''), 'debut');
        $fin = $this->dateHeure((string) ($d['fin'] ?? ''), 'fin');
        $maintenant = CarbonImmutable::now()->addMinute()->format('Y-m-d H:i:s');
        if ($fin < $debut) {
            throw ValidationException::withMessages(['fin' => 'La fin ne peut pas précéder le début.']);
        }
        if ($fin > $maintenant) {
            throw ValidationException::withMessages(['fin' => 'Une ronde ne peut pas se terminer dans le futur.']);
        }
        if ($debut < CarbonImmutable::now()->subDays(self::ANCIENNETE_MAX_JOURS)->format('Y-m-d H:i:s')) {
            throw ValidationException::withMessages(['debut' => 'Une ronde de plus de '.self::ANCIENNETE_MAX_JOURS.' jours ne se saisit plus.']);
        }
        if ((int) round((CarbonImmutable::parse($fin)->getTimestamp() - CarbonImmutable::parse($debut)->getTimestamp()) / 60) > self::DUREE_MAX_MIN) {
            throw ValidationException::withMessages(['fin' => 'Une ronde dure au plus '.(self::DUREE_MAX_MIN / 60).' heures.']);
        }
        $observations = $this->texte($d['observations'] ?? null, 300, 'observations');
        $vacationId = ($d['vacation_id'] ?? null) === null || $d['vacation_id'] === '' ? null : (int) $d['vacation_id'];
        $agentId = ($d['agent_id'] ?? null) === null || $d['agent_id'] === '' ? null : (int) $d['agent_id'];

        return DB::transaction(function () use ($acteur, $societe, $rondeId, $debut, $fin, $maintenant, $observations, $vacationId, $agentId, $d): ExecutionRonde031 {
            $ronde = Ronde031::query()->whereKey($rondeId)->lockForUpdate()->firstOrFail();
            if (! $ronde->actif) {
                throw ValidationException::withMessages(['ronde' => 'Cette ronde est désactivée.']);
            }
            if ($vacationId !== null) {
                $v = Vacation030::query()->whereKey($vacationId)->lockForUpdate()->first();
                if ($v === null) {
                    throw ValidationException::withMessages(['vacation_id' => 'Vacation introuvable dans cette société.']);
                }
                if ((int) $v->poste_id !== (int) $ronde->poste_id) {
                    throw ValidationException::withMessages(['vacation_id' => 'Cette vacation concerne un autre poste que celui de la ronde.']);
                }
                if (! in_array($v->statut, ['en_cours', 'terminee'], true) || $v->arrivee_le === null) {
                    throw ValidationException::withMessages(['vacation_id' => 'La vacation doit être en cours ou terminée (arrivée de l’agent pointée).']);
                }
                $finPresence = $v->depart_le === null ? $maintenant : (string) $v->depart_le;
                if ($debut < (string) $v->arrivee_le || $fin > $finPresence) {
                    throw ValidationException::withMessages(['debut' => 'La ronde doit se situer pendant la présence de l’agent (arrivée '.substr((string) $v->arrivee_le, 0, 16).($v->depart_le === null ? ', encore en poste' : ', départ '.substr((string) $v->depart_le, 0, 16)).').']);
                }
                $agentId = $v->agent_id === null ? null : (int) $v->agent_id;
            } elseif ($agentId !== null) {
                $a = Agent030::query()->find($agentId);
                if ($a === null || $a->statut !== 'actif') {
                    throw ValidationException::withMessages(['agent_id' => 'Agent introuvable ou inactif.']);
                }
            }
            $doublon = DB::table('executions_ronde_031')->where('societe_id', $societe)->where('ronde_id', $ronde->id)
                ->where('debut', '<', $fin)->where('fin', '>', $debut);
            $vacationId === null ? $doublon->whereNull('vacation_id') : $doublon->where('vacation_id', $vacationId);
            $agentId === null ? $doublon->whereNull('agent_id') : $doublon->where('agent_id', $agentId);
            if ($doublon->exists()) {
                throw ValidationException::withMessages(['debut' => 'Une exécution de cette ronde est déjà enregistrée sur cette plage.']);
            }

            $points = $this->points((int) $ronde->id);
            if ($points === []) {
                throw ValidationException::withMessages(['ronde' => 'Cette ronde n’a aucun point de contrôle actif.']);
            }
            $soumis = (array) ($d['controles'] ?? []);
            $actifs = array_map(static fn ($p): int => (int) $p->id, $points);
            foreach (array_keys($soumis) as $cle) {
                if (! in_array((int) $cle, $actifs, true)) {
                    throw ValidationException::withMessages(['controles.'.$cle => 'Ce point n’appartient pas à cette ronde.']);
                }
            }
            $compte = ['ok' => 0, 'anomalie' => 0, 'non_visite' => 0];
            $lignes = [];
            foreach ($points as $p) {
                $l = (array) ($soumis[$p->id] ?? []);
                $resultat = (string) ($l['resultat'] ?? '') === '' ? 'non_visite' : (string) $l['resultat'];
                if (! array_key_exists($resultat, self::RESULTATS)) {
                    throw ValidationException::withMessages(['controles.'.$p->id.'.resultat' => 'Résultat inconnu.']);
                }
                $note = $this->texte($l['note'] ?? null, 300, 'controles.'.$p->id.'.note');
                if ($resultat === 'anomalie' && ($note === null || mb_strlen($note) < 3)) {
                    throw ValidationException::withMessages(['controles.'.$p->id.'.note' => 'Décrivez l’anomalie constatée (3 caractères au moins).']);
                }
                $heure = null;
                if (($l['heure'] ?? '') !== '') {
                    $heure = $this->dateHeure((string) $l['heure'], 'controles.'.$p->id.'.heure');
                    if ($heure < $debut || $heure > $fin) {
                        throw ValidationException::withMessages(['controles.'.$p->id.'.heure' => 'L’heure du contrôle doit se situer pendant la ronde.']);
                    }
                }
                $compte[$resultat]++;
                $lignes[] = ['societe_id' => $societe, 'point_id' => (int) $p->id, 'heure' => $heure, 'resultat' => $resultat, 'note' => $note];
            }
            $e = ExecutionRonde031::query()->create(['ronde_id' => $ronde->id, 'vacation_id' => $vacationId, 'agent_id' => $agentId, 'debut' => $debut, 'fin' => $fin,
                'statut' => Calcul::statutExecution(count($points), $compte['non_visite']), 'nb_points' => count($points), 'nb_ok' => $compte['ok'],
                'nb_anomalies' => $compte['anomalie'], 'nb_non_visites' => $compte['non_visite'], 'observations' => $observations, 'created_by' => $acteur->id]);
            $e->refresh();
            DB::table('controles_ronde_031')->insert(array_map(static fn (array $l): array => $l + ['execution_id' => (int) $e->id], $lignes));
            $this->auditer($societe, 'executions_ronde_031', (int) $e->id, 'create', null, $e->getAttributes());
            return $e;
        });
    }

    // ------------------------------------------------------------------ historique et taux

    /** @param array{poste_id?: mixed, ronde_id?: mixed, statut?: ?string, du?: ?string, au?: ?string, anomalies?: mixed} $f */
    public function executions(array $f): Builder
    {
        $t = 'executions_ronde_031';
        $q = ExecutionRonde031::query()->join('rondes_031 as r', 'r.id', '=', $t.'.ronde_id')->join('postes_garde_030 as p', 'p.id', '=', 'r.poste_id')
            ->leftJoin('agents_030 as a', 'a.id', '=', $t.'.agent_id')
            ->select($t.'.*', 'r.nom as ronde_nom', 'p.nom as poste_nom', 'a.nom as agent_nom', 'a.prenom as agent_prenom');
        if (! empty($f['poste_id'])) {
            $q->where('r.poste_id', (int) $f['poste_id']);
        }
        if (! empty($f['ronde_id'])) {
            $q->where($t.'.ronde_id', (int) $f['ronde_id']);
        }
        if (! empty($f['statut'])) {
            $q->where($t.'.statut', $f['statut']);
        }
        if (! empty($f['du'])) {
            $q->where($t.'.debut', '>=', $f['du'].' 00:00:00');
        }
        if (! empty($f['au'])) {
            $q->where($t.'.debut', '<=', $f['au'].' 23:59:59');
        }
        if (! empty($f['anomalies'])) {
            $q->where($t.'.nb_anomalies', '>', 0);
        }
        return $q->orderByDesc($t.'.debut')->orderByDesc($t.'.id');
    }

    /** @return array{execution: object, controles: list<object>, incidents: list<object>} */
    public function detail(int $executionId): array
    {
        $societe = SocieteActive::id(Auth::user());
        $e = $this->executions([])->where('executions_ronde_031.id', $executionId)->firstOrFail();
        $controles = DB::table('controles_ronde_031 as c')->join('points_ronde_031 as p', 'p.id', '=', 'c.point_id')
            ->where('c.societe_id', $societe)->where('c.execution_id', $executionId)->orderBy('p.ordre')->orderBy('p.id')
            ->get(['p.libelle', 'p.repere', 'c.resultat', 'c.note', 'c.heure'])->all();
        $incidents = DB::table('incidents_031')->where('societe_id', $societe)->where('execution_id', $executionId)->orderBy('id')->get(['id', 'type', 'gravite', 'statut', 'survenu_le'])->all();
        return ['execution' => $e, 'controles' => $controles, 'incidents' => $incidents];
    }

    /**
     * Taux de réalisation des rondes d'un mois : pour chaque ronde active à fréquence, une ronde est attendue par période complète de présence
     * pointée sur le poste (vacations terminées du mois) ; sont comptées les exécutions COMPLÈTES rattachées à ces vacations.
     *
     * @return array{mois: string, lignes: list<array<string, mixed>>, total: array<string, mixed>}
     */
    public function tauxRealisation(string $mois, ?int $posteId = null): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mois)) {
            throw ValidationException::withMessages(['mois' => 'Mois invalide (AAAA-MM).']);
        }
        $debut = CarbonImmutable::parse($mois.'-01')->startOfMonth();
        $vq = Vacation030::query()->where('statut', 'terminee')->whereNotNull('arrivee_le')->whereNotNull('depart_le')
            ->whereBetween('debut', [$debut->format('Y-m-d H:i:s'), $debut->endOfMonth()->format('Y-m-d H:i:s')]);
        $rq = Ronde031::query()->join('postes_garde_030 as p', 'p.id', '=', 'rondes_031.poste_id')->select('rondes_031.*', 'p.nom as poste_nom')->orderBy('p.nom')->orderBy('rondes_031.nom');
        if ($posteId !== null) {
            $vq->where('poste_id', $posteId);
            $rq->where('rondes_031.poste_id', $posteId);
        }
        $vacations = $vq->get(['id', 'poste_id', 'arrivee_le', 'depart_le']);
        $parPoste = [];
        foreach ($vacations as $v) {
            $parPoste[(int) $v->poste_id][] = (int) $v->id;
        }
        $minutes = [];
        foreach ($vacations as $v) {
            $minutes[(int) $v->id] = (int) round((CarbonImmutable::parse((string) $v->depart_le)->getTimestamp() - CarbonImmutable::parse((string) $v->arrivee_le)->getTimestamp()) / 60);
        }
        $executions = $vacations->isEmpty() ? collect() : ExecutionRonde031::query()->whereIn('vacation_id', array_keys($minutes))->get(['ronde_id', 'vacation_id', 'statut', 'nb_anomalies']);
        $lignes = [];
        $total = ['attendues' => 0, 'completes' => 0, 'incompletes' => 0, 'anomalies' => 0];
        foreach ($rq->get() as $r) {
            $idsVacations = $parPoste[(int) $r->poste_id] ?? [];
            $attendues = 0;
            if ($r->actif && $r->frequence_min !== null) {
                foreach ($idsVacations as $vid) {
                    $attendues += Calcul::attendues($minutes[$vid], (int) $r->frequence_min);
                }
            }
            $faites = $executions->where('ronde_id', $r->id);
            $completes = $faites->where('statut', 'complete')->count();
            $incompletes = $faites->where('statut', 'incomplete')->count();
            if ($attendues === 0 && $faites->isEmpty()) {
                continue;
            }
            $anomalies = (int) $faites->sum('nb_anomalies');
            $lignes[] = ['ronde' => $r->nom, 'poste' => $r->poste_nom, 'frequence_min' => $r->frequence_min, 'actif' => (bool) $r->actif, 'attendues' => $attendues,
                'completes' => $completes, 'incompletes' => $incompletes, 'anomalies' => $anomalies, 'taux' => Calcul::taux($completes, $attendues)];
            $total['attendues'] += $attendues;
            $total['completes'] += $completes;
            $total['incompletes'] += $incompletes;
            $total['anomalies'] += $anomalies;
        }
        return ['mois' => $mois, 'lignes' => $lignes, 'total' => $total + ['taux' => Calcul::taux(min($total['completes'], $total['attendues']), $total['attendues'])]];
    }

    // ------------------------------------------------------------------ interne

    private function exiger(User $acteur, string $droit): void
    {
        $ok = $droit === 'gerer' ? AccesGardiennage030::gerer($acteur) : AccesGardiennage030::planifier($acteur);
        abort_unless($ok && (int) Auth::id() === (int) $acteur->id, 403);
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliser(array $d, ?Ronde031 $existante): array
    {
        $poste = PosteGarde030::query()->find((int) ($d['poste_id'] ?? 0));
        if ($poste === null) {
            throw ValidationException::withMessages(['poste_id' => 'Poste introuvable dans cette société.']);
        }
        $nom = trim((string) ($d['nom'] ?? ''));
        if ($nom === '' || mb_strlen($nom) > 150) {
            throw ValidationException::withMessages(['nom' => 'Nom de la ronde obligatoire (150 caractères maximum).']);
        }
        $doublon = Ronde031::query()->where('poste_id', $poste->id)->where('nom', $nom);
        if ($existante !== null) {
            $doublon->whereKeyNot($existante->id);
        }
        if ($doublon->exists()) {
            throw ValidationException::withMessages(['nom' => 'Ce poste a déjà une ronde portant ce nom.']);
        }
        $freq = ($d['frequence_min'] ?? null) === null || $d['frequence_min'] === '' ? null : (int) $d['frequence_min'];
        if ($freq !== null && ($freq < 15 || $freq > 720)) {
            throw ValidationException::withMessages(['frequence_min' => 'Fréquence entre 15 et 720 minutes (vide pour une ronde ponctuelle).']);
        }
        $consignes = trim((string) ($d['consignes'] ?? ''));
        if (mb_strlen($consignes) > 5000) {
            throw ValidationException::withMessages(['consignes' => '5000 caractères maximum.']);
        }
        return ['poste_id' => (int) $poste->id, 'nom' => $nom, 'consignes' => $consignes === '' ? null : $consignes, 'frequence_min' => $freq];
    }

    /** @return list<array{libelle: string, repere: ?string}> */
    private function parserPoints(string $texte): array
    {
        $points = [];
        $libelles = [];
        $reperes = [];
        foreach (preg_split('/\R/u', $texte) ?: [] as $ligne) {
            $ligne = trim($ligne);
            if ($ligne === '') {
                continue;
            }
            [$libelle, $repere] = array_map('trim', array_pad(explode('|', $ligne, 2), 2, ''));
            if ($libelle === '' || mb_strlen($libelle) > 150 || mb_strlen($repere) > 80) {
                throw ValidationException::withMessages(['points' => 'Chaque point : un libellé (150 caractères) et, facultativement, un repère (80 caractères) après « | ».']);
            }
            if (isset($libelles[mb_strtolower($libelle)])) {
                throw ValidationException::withMessages(['points' => 'Point en double : '.$libelle.'.']);
            }
            $libelles[mb_strtolower($libelle)] = true;
            if ($repere !== '') {
                if (isset($reperes[mb_strtolower($repere)])) {
                    throw ValidationException::withMessages(['points' => 'Repère en double : '.$repere.'.']);
                }
                $reperes[mb_strtolower($repere)] = true;
            }
            $points[] = ['libelle' => $libelle, 'repere' => $repere === '' ? null : $repere];
        }
        if ($points === [] || count($points) > self::MAX_POINTS) {
            throw ValidationException::withMessages(['points' => 'Une ronde compte de 1 à '.self::MAX_POINTS.' points (un par ligne).']);
        }
        return $points;
    }

    /**
     * Aligne les points sur la liste donnée : correspondance par libellé ; un point retiré qui a déjà des contrôles est désactivé (l'historique
     * reste lisible), sinon supprimé ; un point retiré puis rajouté est réactivé. @param list<array{libelle: string, repere: ?string}> $points
     */
    private function synchroniserPoints(int $societe, int $rondeId, array $points): bool
    {
        $existants = DB::table('points_ronde_031')->where('societe_id', $societe)->where('ronde_id', $rondeId)->lockForUpdate()->get()
            ->keyBy(static fn ($p): string => mb_strtolower((string) $p->libelle));
        $avant = $existants->map(static fn ($p): array => [$p->libelle, $p->repere, (int) $p->ordre, (int) $p->actif])->all();
        DB::table('points_ronde_031')->where('societe_id', $societe)->where('ronde_id', $rondeId)->update(['repere' => null]); // évite les collisions d'unicité lors d'un échange de repères
        $gardes = [];
        foreach ($points as $i => $p) {
            $cle = mb_strtolower($p['libelle']);
            $gardes[$cle] = true;
            if (isset($existants[$cle])) {
                DB::table('points_ronde_031')->where('id', $existants[$cle]->id)->update(['libelle' => $p['libelle'], 'repere' => $p['repere'], 'ordre' => $i + 1, 'actif' => 1, 'updated_at' => now()]);
            } else {
                DB::table('points_ronde_031')->insert(['societe_id' => $societe, 'ronde_id' => $rondeId, 'ordre' => $i + 1, 'libelle' => $p['libelle'], 'repere' => $p['repere'],
                    'actif' => 1, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        foreach ($existants as $cle => $p) {
            if (isset($gardes[$cle])) {
                continue;
            }
            if (DB::table('controles_ronde_031')->where('point_id', $p->id)->exists()) {
                DB::table('points_ronde_031')->where('id', $p->id)->update(['actif' => 0, 'updated_at' => now()]);
            } else {
                DB::table('points_ronde_031')->where('id', $p->id)->delete();
            }
        }
        $apres = DB::table('points_ronde_031')->where('societe_id', $societe)->where('ronde_id', $rondeId)->orderBy('id')->get()
            ->keyBy(static fn ($p): string => mb_strtolower((string) $p->libelle))->map(static fn ($p): array => [$p->libelle, $p->repere, (int) $p->ordre, (int) $p->actif])->all();
        return $avant !== $apres;
    }

    private function dateHeure(string $valeur, string $champ): string
    {
        foreach (['Y-m-d\TH:i', 'Y-m-d H:i:s', 'Y-m-d H:i'] as $format) {
            $d = \DateTimeImmutable::createFromFormat('!'.$format, trim($valeur));
            if ($d !== false && $d->format($format) === trim($valeur)) {
                return $d->format('Y-m-d H:i:s');
            }
        }
        throw ValidationException::withMessages([$champ => 'Date et heure invalides.']);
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
    private function auditer(int $societe, string $table, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => $table, 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
