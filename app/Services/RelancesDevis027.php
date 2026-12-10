<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\DevisCommercial025;
use App\Models\User;
use App\Support\AccesDevis025;
use App\Support\SocieteActive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Relances de devis. Aucune tâche planifiée : la liste « à relancer » est CALCULÉE à chaque lecture à partir de l'état des devis
 * et du journal des relances, par une règle unique (appliquer) partagée par la liste, le tableau de bord et le pipeline du groupe.
 *
 * Règle — un devis ENVOYÉ, valable ou expiré depuis moins de 30 jours, est « à relancer » si :
 *   - jamais relancé : envoyé depuis 5 jours ou plus, OU valable encore 7 jours ou moins (ou déjà expiré) ;
 *   - déjà relancé : la date de prochaine relance prévue est atteinte ; à défaut de date prévue, 3 jours se sont écoulés depuis la dernière relance.
 * Un devis expiré depuis plus de 30 jours et toujours « envoyé » est « à clôturer » (refus ou annulation à saisir).
 */
final class RelancesDevis027
{
    public const CANAUX = ['telephone' => 'Téléphone', 'email' => 'E-mail', 'visite' => 'Visite', 'whatsapp' => 'WhatsApp', 'autre' => 'Autre'];
    public const CATEGORIES = ['echeance' => 'Validité proche', 'rappel' => 'Rappel prévu', 'expire' => 'Expiré récemment', 'sans_reponse' => 'Sans réponse'];
    public const SANS_REPONSE_JOURS = 5;
    public const ECHEANCE_JOURS = 7;
    public const PAUSE_JOURS = 3;
    public const CLOTURE_JOURS = 30;

    /**
     * Applique la règle « à relancer » à une requête sur devis_commerciaux_025 (alias ou nom de table $t).
     * Ajoute les jointures « ld » (dernière relance) et « lr » (son détail).
     */
    public static function appliquer($q, string $t, ?string $aujourdhui = null): void
    {
        $aujourdhui ??= now()->toDateString();
        $sansReponse = now()->parse($aujourdhui)->subDays(self::SANS_REPONSE_JOURS)->toDateString();
        $echeance = now()->parse($aujourdhui)->addDays(self::ECHEANCE_JOURS)->toDateString();
        $plancher = now()->parse($aujourdhui)->subDays(self::CLOTURE_JOURS)->toDateString();
        $dernieres = DB::table('relances_devis_027 as r1')->selectRaw('r1.devis_id, MAX(r1.id) AS dernier_id')->groupBy('r1.devis_id');
        $q->leftJoinSub($dernieres, 'ld', 'ld.devis_id', '=', $t.'.id')
            ->leftJoin('relances_devis_027 as lr', 'lr.id', '=', 'ld.dernier_id')
            ->where($t.'.statut', 'envoye')
            ->where($t.'.date_validite', '>=', $plancher)
            ->where(static function ($w) use ($t, $aujourdhui, $sansReponse, $echeance): void {
                $w->where(static function ($x) use ($t, $sansReponse, $echeance): void {
                    $x->whereNull('lr.id')->where(static function ($y) use ($t, $sansReponse, $echeance): void {
                        $y->where($t.'.date_envoi', '<=', $sansReponse)->orWhere($t.'.date_validite', '<=', $echeance);
                    });
                })->orWhere(static function ($x) use ($aujourdhui): void {
                    $x->whereNotNull('lr.id')
                        ->whereRaw('COALESCE(lr.prochaine_relance, DATE_ADD(lr.date_relance, INTERVAL '.self::PAUSE_JOURS.' DAY)) <= ?', [$aujourdhui]);
                });
            });
    }

    /** Devis envoyés expirés depuis plus de 30 jours : à clôturer. */
    public static function appliquerACloturer($q, string $t, ?string $aujourdhui = null): void
    {
        $aujourdhui ??= now()->toDateString();
        $q->where($t.'.statut', 'envoye')->where($t.'.date_validite', '<', now()->parse($aujourdhui)->subDays(self::CLOTURE_JOURS)->toDateString());
    }

    /** @return array<int, array{a_relancer: int, a_cloturer: int}> par société */
    public static function comptesParSociete(?int $societe): array
    {
        $sorties = [];
        $q = DB::table('devis_commerciaux_025 as d');
        self::appliquer($q, 'd');
        if ($societe !== null) {
            $q->where('d.societe_id', $societe);
        }
        foreach ($q->selectRaw('d.societe_id, COUNT(*) AS n')->groupBy('d.societe_id')->get() as $r) {
            $sorties[(int) $r->societe_id] = ['a_relancer' => (int) $r->n, 'a_cloturer' => 0];
        }
        $c = DB::table('devis_commerciaux_025 as d');
        self::appliquerACloturer($c, 'd');
        if ($societe !== null) {
            $c->where('d.societe_id', $societe);
        }
        foreach ($c->selectRaw('d.societe_id, COUNT(*) AS n')->groupBy('d.societe_id')->get() as $r) {
            $sorties[(int) $r->societe_id] ??= ['a_relancer' => 0, 'a_cloturer' => 0];
            $sorties[(int) $r->societe_id]['a_cloturer'] = (int) $r->n;
        }
        return $sorties;
    }

    /** Liste de travail de la société active, la plus urgente d'abord. */
    public function liste(?string $categorie = null): Builder
    {
        $t = 'devis_commerciaux_025';
        $aujourdhui = now()->toDateString();
        $echeance = now()->addDays(self::ECHEANCE_JOURS)->toDateString();
        $q = DevisCommercial025::query()
            ->leftJoin('clients as c', static fn ($j) => $j->on('c.id', '=', $t.'.client_id')->on('c.societe_id', '=', $t.'.societe_id'))
            ->leftJoin('prospects as p', static fn ($j) => $j->on('p.id', '=', $t.'.prospect_id')->on('p.societe_id', '=', $t.'.societe_id'));
        self::appliquer($q, $t);
        $q->select($t.'.*', 'c.nom as client_nom', 'p.nom as prospect_nom', 'c.email as client_email', 'p.email as prospect_email',
            'lr.date_relance as derniere_relance', 'lr.canal as dernier_canal', 'lr.prochaine_relance as prochaine_relance',
            DB::raw('(SELECT COUNT(*) FROM relances_devis_027 x WHERE x.devis_id = '.$t.'.id) AS nb_relances'));
        match ($categorie) {
            'expire' => $q->where($t.'.date_validite', '<', $aujourdhui),
            'echeance' => $q->where($t.'.date_validite', '>=', $aujourdhui)->where($t.'.date_validite', '<=', $echeance),
            'rappel' => $q->where($t.'.date_validite', '>', $echeance)->whereNotNull('lr.prochaine_relance')->where('lr.prochaine_relance', '<=', $aujourdhui),
            'sans_reponse' => $q->where($t.'.date_validite', '>', $echeance)->whereNull('lr.prochaine_relance'),
            default => null,
        };
        return $q->orderByRaw('CASE WHEN '.$t.'.date_validite >= ? AND '.$t.'.date_validite <= ? THEN 0 WHEN lr.prochaine_relance IS NOT NULL AND lr.prochaine_relance <= ? THEN 1 WHEN '.$t.'.date_validite < ? THEN 2 ELSE 3 END',
            [$aujourdhui, $echeance, $aujourdhui, $aujourdhui])->orderBy($t.'.date_validite')->orderBy($t.'.id');
    }

    /** Catégorie d'affichage d'une ligne de la liste (même priorité que le tri). */
    public static function categorie(object $ligne, ?string $aujourdhui = null): string
    {
        $aujourdhui ??= now()->toDateString();
        $echeance = now()->parse($aujourdhui)->addDays(self::ECHEANCE_JOURS)->toDateString();
        $validite = (string) $ligne->date_validite;
        if ($validite < $aujourdhui) {
            return 'expire';
        }
        if ($validite <= $echeance) {
            return 'echeance';
        }
        return ($ligne->prochaine_relance ?? null) !== null && (string) $ligne->prochaine_relance <= $aujourdhui ? 'rappel' : 'sans_reponse';
    }

    /** @param array{date_relance?: string, canal?: string, note?: string, prochaine_relance?: ?string} $d */
    public function enregistrer(User $acteur, int $devisId, array $d): void
    {
        abort_unless(AccesDevis025::ecrire($acteur), 403);
        abort_unless((int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $canal = (string) ($d['canal'] ?? '');
        if (! array_key_exists($canal, self::CANAUX)) {
            throw ValidationException::withMessages(['canal' => 'Canal de relance inconnu.']);
        }
        $note = trim((string) ($d['note'] ?? ''));
        if (mb_strlen($note) < 3 || mb_strlen($note) > 500) {
            throw ValidationException::withMessages(['note' => 'Note obligatoire (3 à 500 caractères) : ce qui a été dit ou convenu.']);
        }
        $date = $this->date((string) ($d['date_relance'] ?? now()->toDateString()), 'date_relance');
        $prochaine = ($d['prochaine_relance'] ?? null) === null || $d['prochaine_relance'] === '' ? null : $this->date((string) $d['prochaine_relance'], 'prochaine_relance');
        if ($date > now()->toDateString()) {
            throw ValidationException::withMessages(['date_relance' => 'La date de relance ne peut pas être dans le futur.']);
        }
        if ($prochaine !== null && ($prochaine <= $date || $prochaine > now()->addDays(365)->toDateString())) {
            throw ValidationException::withMessages(['prochaine_relance' => 'La prochaine relance doit suivre la relance et tenir dans l’année.']);
        }
        DB::transaction(function () use ($acteur, $societe, $devisId, $canal, $note, $date, $prochaine): void {
            $devis = DevisCommercial025::query()->whereKey($devisId)->lockForUpdate()->firstOrFail();
            if ($devis->statut !== 'envoye') {
                throw ValidationException::withMessages(['devis' => 'Seul un devis envoyé peut être relancé.']);
            }
            if ($date < (string) $devis->date_envoi) {
                throw ValidationException::withMessages(['date_relance' => 'La relance ne peut pas précéder l’envoi du devis ('.$devis->date_envoi.').']);
            }
            $id = DB::table('relances_devis_027')->insertGetId(['societe_id' => $societe, 'devis_id' => $devis->id,
                'date_relance' => $date, 'canal' => $canal, 'note' => mb_substr($note, 0, 500),
                'prochaine_relance' => $prochaine, 'created_by' => $acteur->id]);
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'relances_devis_027',
                'row_id' => $id, 'action' => 'create', 'avant' => null,
                'apres' => json_encode(['devis' => $devis->numero, 'canal' => $canal, 'date' => $date, 'prochaine' => $prochaine], JSON_THROW_ON_ERROR)]);
        });
    }

    /** @return list<object> du plus récent au plus ancien */
    public function historique(int $devisId): array
    {
        return DB::table('relances_devis_027 as r')->join('devis_commerciaux_025 as d', 'd.id', '=', 'r.devis_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.created_by')
            ->where('r.devis_id', $devisId)->where('d.societe_id', SocieteActive::id(Auth::user()))
            ->orderByDesc('r.id')->get(['r.date_relance', 'r.canal', 'r.note', 'r.prochaine_relance', 'u.nom as auteur'])->all();
    }

    private function date(string $date, string $champ): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([$champ => 'Date invalide (AAAA-MM-JJ).']);
        }
        return $date;
    }
}
