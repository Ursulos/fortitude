<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Equipement028;
use App\Models\User;
use App\Support\AccesOperations;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Parc d'équipements installés chez les clients : identité, emplacement, garantie, état et historique daté.
 * Un équipement avec numéro de série correspond à une unité physique du stock (article + série) ; il garde sa fiche
 * quand il est retiré, et la retrouve s'il est réinstallé.
 */
final class ParcEquipements028
{
    public const CATEGORIES = ['alarme' => 'Alarme / intrusion', 'video' => 'Vidéosurveillance', 'controle_acces' => 'Contrôle d’accès',
        'incendie' => 'Incendie', 'communication' => 'Communication / transmission', 'autre' => 'Autre'];
    public const STATUTS = ['en_service' => 'En service', 'en_panne' => 'En panne', 'retire' => 'Retiré'];
    public const EVENEMENTS = ['installation' => 'Installation', 'reinstallation' => 'Réinstallation', 'controle' => 'Contrôle', 'panne' => 'Panne',
        'reparation' => 'Remise en service', 'remplacement' => 'Remplacement', 'retrait' => 'Retrait', 'modification' => 'Modification', 'note' => 'Note'];
    public const CONSTATS = ['ok' => 'Contrôlé : en état de marche', 'panne' => 'En panne', 'repare' => 'Réparé / remis en service',
        'remplace' => 'Remplacé (retiré)', 'retire' => 'Retiré'];
    public const GARANTIE_PROCHE_JOURS = 60;

    // ------------------------------------------------------------------ lecture

    /** @param array{client_id?: mixed, statut?: ?string, categorie?: ?string, garantie?: ?string, q?: ?string} $f */
    public function liste(array $f): Builder
    {
        $t = 'equipements_028';
        $aujourdhui = now()->toDateString();
        $q = Equipement028::query()
            ->join('clients as c', static fn ($j) => $j->on('c.id', '=', $t.'.client_id')->on('c.societe_id', '=', $t.'.societe_id'))
            ->leftJoin('sites_clients as s', static fn ($j) => $j->on('s.id', '=', $t.'.site_client_id')->on('s.societe_id', '=', $t.'.societe_id'))
            ->select($t.'.*', 'c.nom as client_nom', 's.nom as site_nom');
        if (! empty($f['client_id'])) {
            $q->where($t.'.client_id', (int) $f['client_id']);
        }
        if (! empty($f['statut'])) {
            $q->where($t.'.statut', $f['statut']);
        }
        if (! empty($f['categorie'])) {
            $q->where($t.'.categorie', $f['categorie']);
        }
        match ($f['garantie'] ?? null) {
            'sous' => $q->where($t.'.garantie_jusqu_au', '>=', $aujourdhui),
            'bientot' => $q->where($t.'.statut', '!=', 'retire')->whereBetween($t.'.garantie_jusqu_au', [$aujourdhui, now()->addDays(self::GARANTIE_PROCHE_JOURS)->toDateString()]),
            'expiree' => $q->where($t.'.garantie_jusqu_au', '<', $aujourdhui),
            default => null,
        };
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where($t.'.designation', 'like', $terme)->orWhere($t.'.numero_serie', 'like', $terme)
                ->orWhere($t.'.emplacement', 'like', $terme)->orWhere($t.'.marque_modele', 'like', $terme));
        }
        return $q->orderBy('c.nom')->orderBy($t.'.designation')->orderBy($t.'.id');
    }

    /** @return array{en_service: int, en_panne: int, retires: int, garantie_proche: int} */
    public function indicateurs(): array
    {
        $aujourdhui = now()->toDateString();
        $r = Equipement028::query()->selectRaw("SUM(statut = 'en_service') AS s, SUM(statut = 'en_panne') AS p, SUM(statut = 'retire') AS r, "
            ."SUM(statut != 'retire' AND garantie_jusqu_au BETWEEN ? AND ?) AS g",
            [$aujourdhui, now()->addDays(self::GARANTIE_PROCHE_JOURS)->toDateString()])->first();
        return ['en_service' => (int) $r->s, 'en_panne' => (int) $r->p, 'retires' => (int) $r->r, 'garantie_proche' => (int) $r->g];
    }

    /** @return list<object> du plus récent au plus ancien */
    public function historique(int $equipementId): array
    {
        return DB::table('evenements_equipement_028 as e')->leftJoin('users as u', 'u.id', '=', 'e.created_by')
            ->where('e.equipement_id', $equipementId)->where('e.societe_id', SocieteActive::id(Auth::user()))
            ->orderByDesc('e.id')->get(['e.date_evenement', 'e.type', 'e.description', 'e.intervention_id', 'u.nom as auteur'])->all();
    }

    // ------------------------------------------------------------------ écriture

    /** @param array<string, mixed> $d */
    public function creer(User $acteur, array $d): Equipement028
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $v = $this->normaliser($d, $societe, null);
        return DB::transaction(function () use ($acteur, $societe, $v): Equipement028 {
            $e = Equipement028::query()->create($v + ['statut' => 'en_service', 'created_by' => $acteur->id]);
            $e->refresh();
            $this->evenement($societe, (int) $e->id, 'installation', $v['date_installation'], 'Installation enregistrée'.($v['emplacement'] ? ' — '.$v['emplacement'] : ''), null, $acteur->id);
            $this->auditer($societe, $acteur->id, (int) $e->id, 'create', null, $e->getAttributes());
            return $e;
        });
    }

    /** @param array<string, mixed> $d */
    public function modifier(User $acteur, int $id, array $d): Equipement028
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        return DB::transaction(function () use ($acteur, $societe, $id, $d): Equipement028 {
            $e = Equipement028::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if (($d['client_id'] ?? $e->client_id) !== null && (int) ($d['client_id'] ?? $e->client_id) !== (int) $e->client_id) {
                throw ValidationException::withMessages(['client_id' => 'Le client d’un équipement ne se modifie pas : retirez-le puis réinstallez-le.']);
            }
            $v = $this->normaliser($d + ['client_id' => $e->client_id], $societe, $e);
            $avant = $e->getAttributes();
            $e->fill($v);
            $changes = array_keys($e->getDirty());
            if ($changes === []) {
                return $e;
            }
            $e->save();
            $this->evenement($societe, (int) $e->id, 'modification', now()->toDateString(), 'Fiche modifiée : '.implode(', ', $changes), null, $acteur->id);
            $this->auditer($societe, $acteur->id, (int) $e->id, 'update', $avant, $e->getAttributes());
            return $e;
        });
    }

    public function changerStatut(User $acteur, int $id, string $statut, string $note): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        if (! array_key_exists($statut, self::STATUTS)) {
            throw ValidationException::withMessages(['statut' => 'Statut inconnu.']);
        }
        $note = trim($note);
        if ($statut !== 'en_service' && (mb_strlen($note) < 3 || mb_strlen($note) > 300)) {
            throw ValidationException::withMessages(['note' => 'Note obligatoire (3 à 300 caractères) pour une panne ou un retrait.']);
        }
        if (mb_strlen($note) > 300) {
            throw ValidationException::withMessages(['note' => '300 caractères maximum.']);
        }
        DB::transaction(function () use ($acteur, $societe, $id, $statut, $note): void {
            $e = Equipement028::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($e->statut === 'retire') {
                throw ValidationException::withMessages(['statut' => 'Un équipement retiré ne change plus d’état : utilisez « Réinstaller ».']);
            }
            if ($e->statut === $statut) {
                throw ValidationException::withMessages(['statut' => 'L’équipement est déjà dans cet état.']);
            }
            $type = ['en_panne' => 'panne', 'retire' => 'retrait', 'en_service' => 'reparation'][$statut];
            $this->poserStatut($societe, $acteur->id, $e, $statut, $type, $note !== '' ? $note : 'Remis en service', null);
        });
    }

    /** @param array{client_id?: mixed, site_client_id?: mixed, contrat_id?: mixed, date_installation?: string, emplacement?: ?string} $d */
    public function reinstaller(User $acteur, int $id, array $d): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($acteur, $societe, $id, $d): void {
            $e = Equipement028::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($e->statut !== 'retire') {
                throw ValidationException::withMessages(['statut' => 'Seul un équipement retiré peut être réinstallé.']);
            }
            $v = $this->normaliser(['client_id' => $d['client_id'] ?? $e->client_id, 'site_client_id' => $d['site_client_id'] ?? null,
                'contrat_id' => $d['contrat_id'] ?? null, 'emplacement' => $d['emplacement'] ?? null, 'designation' => $e->designation,
                'categorie' => $e->categorie, 'marque_modele' => $e->marque_modele, 'numero_serie' => $e->numero_serie, 'article_id' => $e->article_id,
                'date_installation' => $d['date_installation'] ?? now()->toDateString(), 'garantie_jusqu_au' => $e->garantie_jusqu_au], $societe, $e);
            $avant = $e->getAttributes();
            $e->fill(['client_id' => $v['client_id'], 'site_client_id' => $v['site_client_id'], 'contrat_id' => $v['contrat_id'],
                'emplacement' => $v['emplacement'], 'date_installation' => $v['date_installation'], 'statut' => 'en_service']);
            $e->save();
            $this->evenement($societe, (int) $e->id, 'reinstallation', $v['date_installation'], 'Réinstallé'.($v['emplacement'] ? ' — '.$v['emplacement'] : ''), null, $acteur->id);
            $this->auditer($societe, $acteur->id, (int) $e->id, 'update', $avant, $e->getAttributes());
        });
    }

    /**
     * Reprend dans le parc les unités à numéro de série actuellement installées d'après le stock (journal de mouvements).
     * N'écrit rien dans le stock. @return array{crees: int, existants: int}
     */
    public function reprendreDepuisStock(User $acteur): array
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        abort_unless(\App\Support\AccesStock021I::voir($acteur) && ModulesSocietes022::autoriseDansSociete($acteur, $societe, 'stock', false), 403);
        return DB::transaction(function () use ($acteur, $societe): array {
            $crees = 0;
            $existants = 0;
            foreach (app(StockMateriel021I::class)->seriesInstallees($societe) as $s) {
                $deja = Equipement028::query()->where('article_id', (int) $s->article_id)->where('numero_serie', (string) $s->numero_serie)->first();
                if ($deja !== null) {
                    $existants++;
                    continue;
                }
                $dernier = DB::table('mouvements_stock')->where('societe_id', $societe)->where('article_id', $s->article_id)
                    ->where('numero_serie', $s->numero_serie)->where('type', 'sortie_installation')->orderByDesc('date_mouvement')->orderByDesc('id')
                    ->first(['id', 'date_mouvement']);
                $e = Equipement028::query()->create(['client_id' => (int) $s->client_id, 'site_client_id' => $s->site_client_id_021i === null ? null : (int) $s->site_client_id_021i,
                    'article_id' => (int) $s->article_id, 'designation' => mb_substr((string) $s->designation, 0, 200), 'categorie' => 'autre',
                    'numero_serie' => (string) $s->numero_serie, 'date_installation' => $dernier->date_mouvement ?? now()->toDateString(),
                    'statut' => 'en_service', 'mouvement_id' => $dernier->id ?? null, 'created_by' => $acteur->id]);
                $e->refresh();
                $this->evenement($societe, (int) $e->id, 'installation', (string) $e->date_installation, 'Repris du stock (installation enregistrée au journal des mouvements)', null, $acteur->id);
                $this->auditer($societe, $acteur->id, (int) $e->id, 'create', null, $e->getAttributes());
                $crees++;
            }
            return ['crees' => $crees, 'existants' => $existants];
        });
    }

    // ------------------------------------------------------------------ appelé par la clôture d'intervention

    /** Applique le constat d'une intervention sur un équipement (état + historique). */
    public function appliquerConstat(int $societe, ?int $userId, Equipement028 $e, string $constat, ?string $note, int $interventionId, string $date): void
    {
        if ($e->statut === 'retire') {
            throw ValidationException::withMessages(['equipements' => 'L’équipement « '.$e->designation.' » est déjà retiré du parc.']);
        }
        [$statut, $type, $texte] = match ($constat) {
            'ok' => [$e->statut === 'en_panne' ? 'en_service' : $e->statut, $e->statut === 'en_panne' ? 'reparation' : 'controle', 'Contrôlé en état de marche'],
            'panne' => ['en_panne', 'panne', 'Panne constatée'],
            'repare' => ['en_service', 'reparation', 'Réparé / remis en service'],
            'remplace' => ['retire', 'remplacement', 'Remplacé'],
            'retire' => ['retire', 'retrait', 'Retiré'],
        };
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;
        $this->poserStatut($societe, $userId, $e, $statut, $type, $texte.($note ? ' — '.$note : ''), $interventionId, $date);
    }

    /** Installation d'une unité avec numéro de série lors d'une intervention : crée la fiche ou réinstalle l'unité connue. */
    public function enregistrerInstallation(int $societe, ?int $userId, object $ticket, object $article, string $serie, ?int $mouvementId, int $interventionId, string $date): Equipement028
    {
        $e = Equipement028::query()->where('article_id', (int) $article->id)->where('numero_serie', $serie)->lockForUpdate()->first();
        if ($e !== null) {
            $avant = $e->getAttributes();
            $e->fill(['client_id' => (int) $ticket->client_id, 'site_client_id' => $ticket->site_client_id === null ? null : (int) $ticket->site_client_id,
                'contrat_id' => $ticket->contrat_id === null ? null : (int) $ticket->contrat_id, 'date_installation' => $date, 'statut' => 'en_service', 'mouvement_id' => $mouvementId]);
            $e->save();
            $this->evenement($societe, (int) $e->id, 'reinstallation', $date, 'Réinstallé lors de l’intervention (ticket '.$ticket->reference.')', $interventionId, $userId);
            $this->auditer($societe, $userId, (int) $e->id, 'update', $avant, $e->getAttributes());
            return $e;
        }
        $e = Equipement028::query()->create(['client_id' => (int) $ticket->client_id, 'site_client_id' => $ticket->site_client_id === null ? null : (int) $ticket->site_client_id,
            'contrat_id' => $ticket->contrat_id === null ? null : (int) $ticket->contrat_id, 'article_id' => (int) $article->id,
            'designation' => mb_substr((string) $article->designation, 0, 200), 'categorie' => 'autre', 'numero_serie' => $serie,
            'date_installation' => $date, 'statut' => 'en_service', 'mouvement_id' => $mouvementId, 'created_by' => $userId]);
        $e->refresh();
        $this->evenement($societe, (int) $e->id, 'installation', $date, 'Installé lors de l’intervention (ticket '.$ticket->reference.')', $interventionId, $userId);
        $this->auditer($societe, $userId, (int) $e->id, 'create', null, $e->getAttributes());
        return $e;
    }

    /** Retrait d'une unité à numéro de série lors d'une intervention (si elle figure au parc). */
    public function enregistrerRetrait(int $societe, ?int $userId, int $articleId, string $serie, int $interventionId, string $date): void
    {
        $e = Equipement028::query()->where('article_id', $articleId)->where('numero_serie', $serie)->lockForUpdate()->first();
        if ($e !== null && $e->statut !== 'retire') {
            $this->poserStatut($societe, $userId, $e, 'retire', 'retrait', 'Retiré lors de l’intervention (retour au dépôt)', $interventionId, $date);
        }
    }

    // ------------------------------------------------------------------ interne

    private function poserStatut(int $societe, ?int $userId, Equipement028 $e, string $statut, string $type, string $description, ?int $interventionId, ?string $date = null): void
    {
        $avant = $e->getAttributes();
        $e->statut = $statut;
        $e->save();
        $this->evenement($societe, (int) $e->id, $type, $date ?? now()->toDateString(), mb_substr($description, 0, 500), $interventionId, $userId);
        $this->auditer($societe, $userId, (int) $e->id, 'update', $avant, $e->getAttributes());
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesOperations::ecrire($acteur), 403);
        abort_unless((int) Auth::id() === (int) $acteur->id, 403);
    }

    /**
     * @param array<string, mixed> $d
     * @return array<string, mixed>
     */
    private function normaliser(array $d, int $societe, ?Equipement028 $existant): array
    {
        $clientId = ($d['client_id'] ?? null) === null || $d['client_id'] === '' ? null : (int) $d['client_id'];
        if ($clientId === null || ! DB::table('clients')->where('societe_id', $societe)->where('id', $clientId)->exists()) {
            throw ValidationException::withMessages(['client_id' => 'Client obligatoire et appartenant à cette société.']);
        }
        $site = ($d['site_client_id'] ?? null) === null || $d['site_client_id'] === '' ? null : (int) $d['site_client_id'];
        if ($site !== null && ! DB::table('sites_clients')->where('societe_id', $societe)->where('client_id', $clientId)->where('id', $site)->exists()) {
            throw ValidationException::withMessages(['site_client_id' => 'Le site ne correspond pas au client.']);
        }
        $contrat = ($d['contrat_id'] ?? null) === null || $d['contrat_id'] === '' ? null : (int) $d['contrat_id'];
        if ($contrat !== null && ! DB::table('contrats_clients')->where('societe_id', $societe)->where('client_id', $clientId)->where('id', $contrat)->exists()) {
            throw ValidationException::withMessages(['contrat_id' => 'Le contrat ne correspond pas au client.']);
        }
        $article = ($d['article_id'] ?? null) === null || $d['article_id'] === '' ? null : (int) $d['article_id'];
        $articleLigne = null;
        if ($article !== null) {
            $articleLigne = DB::table('articles')->where('societe_id', $societe)->where('id', $article)->first(['id', 'designation', 'actif']);
            if ($articleLigne === null || (! $articleLigne->actif && ($existant === null || (int) $existant->article_id !== $article))) {
                throw ValidationException::withMessages(['article_id' => 'Article introuvable ou inactif dans cette société.']);
            }
        }
        $designation = trim((string) ($d['designation'] ?? ''));
        if ($designation === '' && $articleLigne !== null) {
            $designation = (string) $articleLigne->designation;
        }
        if ($designation === '' || mb_strlen($designation) > 200) {
            throw ValidationException::withMessages(['designation' => 'Désignation obligatoire (200 caractères maximum).']);
        }
        $categorie = (string) ($d['categorie'] ?? 'autre');
        if (! array_key_exists($categorie, self::CATEGORIES)) {
            throw ValidationException::withMessages(['categorie' => 'Catégorie inconnue.']);
        }
        $marque = $this->texte($d['marque_modele'] ?? null, 150, 'marque_modele');
        $emplacement = $this->texte($d['emplacement'] ?? null, 150, 'emplacement');
        $serie = $this->texte($d['numero_serie'] ?? null, 80, 'numero_serie');
        $date = $this->date((string) ($d['date_installation'] ?? ''), 'date_installation');
        if ($date > now()->toDateString()) {
            throw ValidationException::withMessages(['date_installation' => 'La date d’installation ne peut pas être dans le futur.']);
        }
        $garantie = ($d['garantie_jusqu_au'] ?? null) === null || $d['garantie_jusqu_au'] === '' ? null : $this->date((string) $d['garantie_jusqu_au'], 'garantie_jusqu_au');
        if ($garantie !== null && $garantie < $date) {
            throw ValidationException::withMessages(['garantie_jusqu_au' => 'La fin de garantie ne peut pas précéder l’installation.']);
        }
        if ($serie !== null) {
            $doublon = Equipement028::query()->where('numero_serie', $serie);
            $article === null ? $doublon->whereNull('article_id') : $doublon->where('article_id', $article);
            if ($existant !== null) {
                $doublon->whereKeyNot($existant->id);
            }
            $autre = $doublon->first(['id', 'statut']);
            if ($autre !== null) {
                throw ValidationException::withMessages(['numero_serie' => $autre->statut === 'retire'
                    ? 'Ce numéro de série existe déjà au parc (équipement retiré) : utilisez « Réinstaller ».'
                    : 'Ce numéro de série existe déjà au parc pour cet article.']);
            }
        }
        return ['client_id' => $clientId, 'site_client_id' => $site, 'contrat_id' => $contrat, 'article_id' => $article,
            'designation' => $designation, 'categorie' => $categorie, 'marque_modele' => $marque, 'numero_serie' => $serie,
            'emplacement' => $emplacement, 'date_installation' => $date, 'garantie_jusqu_au' => $garantie];
    }

    private function texte(mixed $v, int $max, string $champ): ?string
    {
        $t = trim((string) ($v ?? ''));
        if (mb_strlen($t) > $max) {
            throw ValidationException::withMessages([$champ => $max.' caractères maximum.']);
        }
        return $t === '' ? null : $t;
    }

    private function date(string $date, string $champ): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([$champ => 'Date invalide (AAAA-MM-JJ).']);
        }
        return $date;
    }

    private function evenement(int $societe, int $equipementId, string $type, string $date, string $description, ?int $interventionId, ?int $userId): void
    {
        DB::table('evenements_equipement_028')->insert(['societe_id' => $societe, 'equipement_id' => $equipementId, 'date_evenement' => $date,
            'type' => $type, 'intervention_id' => $interventionId, 'description' => mb_substr($description, 0, 500), 'created_by' => $userId]);
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, ?int $userId, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $userId, 'table_name' => 'equipements_028', 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR), 'apres' => json_encode($apres, JSON_THROW_ON_ERROR)]);
    }
}
