# Livraison 039 — Notifications : cloche, alertes sonores et e-mails

Installation : voir GUIDE_039_NOTIFICATIONS.md. Prérequis : livraisons 032 à 038 appliquées.
1. `php apply_patch.php livraison_039_notifications.md`
2. `php apply_layout_039.php`
3. `php artisan migrate`
4. (e-mails) régler MAIL_* dans `.env` et planifier `php artisan schedule:run` chaque minute

### FILE: database/migrations/2026_12_12_039000_create_notifications_039.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Notifications. Les notifications ne sont PAS stockées : elles sont calculées à partir de l'état des données (demandes à valider,
 * alarmes en attente...), donc toujours exactes et sans doublon. Ces tables ne gardent que ce qui a été lu, ce qui a déjà été
 * envoyé par e-mail et les préférences de chaque utilisateur.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('notifications_lues_039', static function (Blueprint $t): void {
            $t->unsignedInteger('user_id');
            $t->string('cle', 120);
            $t->dateTime('lue_le');
            $t->primary(['user_id', 'cle'], 'pk_039_lues');
            $t->foreign('user_id', 'fk_039_lues_user')->references('id')->on('users');
        });

        Schema::create('notifications_envoyees_039', static function (Blueprint $t): void {
            $t->unsignedInteger('user_id');
            $t->string('cle', 120);
            $t->enum('canal', ['email'])->default('email');
            $t->dateTime('envoye_le');
            $t->primary(['user_id', 'cle', 'canal'], 'pk_039_envoyees');
            $t->foreign('user_id', 'fk_039_envoyees_user')->references('id')->on('users');
        });

        Schema::create('preferences_notifications_039', static function (Blueprint $t): void {
            $t->unsignedInteger('user_id')->primary();
            $t->boolean('email_actif')->default(false);
            $t->unsignedTinyInteger('niveau_email')->default(2);
            $t->timestamp('updated_at')->nullable();
            $t->foreign('user_id', 'fk_039_preferences_user')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE preferences_notifications_039 ADD CONSTRAINT chk_039_preferences CHECK (niveau_email BETWEEN 1 AND 3)');
    }

    public function down(): void
    {
        Schema::dropIfExists('preferences_notifications_039');
        Schema::dropIfExists('notifications_envoyees_039');
        Schema::dropIfExists('notifications_lues_039');
    }
};
```

### FILE: app/Services/Notifications039/FournisseurNotifications039.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

/**
 * Un fournisseur calcule, pour un utilisateur et une société, les éléments à signaler d'un module. Il ne reçoit que des identifiants
 * (jamais la session) : le même calcul sert à l'affichage et à l'envoi par e-mail.
 *
 * Un élément : cle (stable), niveau (1 information, 2 important, 3 urgent), titre, message, lien (chemin interne), date,
 * actionnable (true : reste affiché tant que la situation n'est pas réglée ; false : disparaît une fois lu).
 */
interface FournisseurNotifications039
{
    /**
     * @param list<string> $roles rôles DIRECTS de l'utilisateur dans la société (en minuscules)
     * @return list<array{cle:string, niveau:int, titre:string, message:string, lien:string, date:string, actionnable:bool}>
     */
    public function elements(int $userId, array $roles, int $societe): array;
}
```

### FILE: app/Services/Notifications039/Outils039.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use Illuminate\Support\Facades\Schema;

/** Outils communs aux fournisseurs. */
trait Outils039
{
    private function tables(string ...$tables): bool
    {
        foreach ($tables as $t) {
            if (! Schema::hasTable($t)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $roles @param list<string> $attendus */
    private function aRole(array $roles, array $attendus): bool
    {
        return array_intersect($roles, $attendus) !== [];
    }

    /** @return array{cle:string, niveau:int, titre:string, message:string, lien:string, date:string, actionnable:bool} */
    private function element(string $cle, int $niveau, string $titre, string $message, string $lien, mixed $date, bool $actionnable): array
    {
        return ['cle' => mb_substr($cle, 0, 120), 'niveau' => $niveau, 'titre' => $titre, 'message' => mb_substr($message, 0, 300), 'lien' => $lien, 'date' => (string) $date, 'actionnable' => $actionnable];
    }

    private function mga(mixed $v): string
    {
        return number_format((float) $v, 0, ',', ' ').' MGA';
    }

    private function jma(mixed $d): string
    {
        return \Illuminate\Support\Carbon::parse((string) $d)->format('d/m/Y');
    }
}
```

### FILE: app/Services/Notifications039/FournisseurAchats.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use Illuminate\Support\Facades\DB;

final class FournisseurAchats implements FournisseurNotifications039
{
    use Outils039;

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('demandes_achat_038')) {
            return [];
        }
        $els = [];
        $lien = route('achats.index', [], false);
        $base = static fn () => DB::table('demandes_achat_038 as d')->join('users as u', 'u.id', '=', 'd.demandeur_id')->where('d.societe_id', $societe);
        $direction = $this->aRole($roles, ['direction']);

        if ($direction) {
            foreach ($base()->where('d.statut', 'demandee')->orderByRaw("(d.urgence = 'urgente') DESC")->orderBy('d.created_at')->limit(30)->get(['d.id', 'd.objet', 'd.montant_estime', 'd.urgence', 'd.created_at', 'u.nom']) as $d) {
                $els[] = $this->element('achat-a-valider-'.$d->id, $d->urgence === 'urgente' ? 3 : 2, 'Demande d’achat à valider'.($d->urgence === 'urgente' ? ' (urgente)' : ''), $d->objet.' — '.$this->mga($d->montant_estime).' — '.$d->nom, $lien, $d->created_at, true);
            }
        }
        if ($this->aRole($roles, ['direction', 'comptable'])) {
            foreach ($base()->where('d.statut', 'achetee')->when(! $direction, fn ($q) => $q->where('d.depassement', 0))->orderBy('d.updated_at')->limit(30)
                ->get(['d.id', 'd.objet', 'd.montant_reel', 'd.depassement', 'd.updated_at', 'u.nom']) as $d) {
                $els[] = $this->element('achat-a-verifier-'.$d->id, $d->depassement ? 2 : 1, 'Justificatif d’achat à vérifier'.($d->depassement ? ' (dépassement)' : ''), $d->objet.' — payé '.$this->mga($d->montant_reel).' — '.$d->nom, $lien, $d->updated_at, true);
            }
        }
        $aujourdhui = now()->toDateString();
        foreach ($base()->where('d.demandeur_id', $userId)->where('d.statut', 'approuvee')->where('d.valide_jusqu_au', '>=', $aujourdhui)->orderBy('d.valide_jusqu_au')->limit(20)
            ->get(['d.id', 'd.objet', 'd.montant_autorise', 'd.valide_jusqu_au', 'd.decide_le']) as $d) {
            $bientot = (string) $d->valide_jusqu_au <= now()->addDays(2)->toDateString();
            $els[] = $this->element('achat-autorise-'.$d->id, $bientot ? 2 : 1, 'Achat autorisé : vous pouvez acheter', $d->objet.' — jusqu’à '.$this->mga($d->montant_autorise).' — valable jusqu’au '.$this->jma($d->valide_jusqu_au), $lien, $d->decide_le, true);
        }
        foreach ($base()->where('d.demandeur_id', $userId)->whereIn('d.statut', ['refusee', 'annulee'])->where('d.updated_at', '>=', now()->subDays(14))->orderByDesc('d.updated_at')->limit(10)
            ->get(['d.id', 'd.objet', 'd.statut', 'd.motif_decision', 'd.updated_at']) as $d) {
            $els[] = $this->element('achat-'.$d->statut.'-'.$d->id, $d->statut === 'refusee' ? 2 : 1, $d->statut === 'refusee' ? 'Demande d’achat refusée' : 'Demande d’achat annulée', $d->objet.($d->motif_decision ? ' — '.$d->motif_decision : ''), $lien, $d->updated_at, false);
        }

        return $els;
    }
}
```

### FILE: app/Services/Notifications039/FournisseurAlarmes.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use App\Support\CatalogueAlarmes035;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class FournisseurAlarmes implements FournisseurNotifications039
{
    use Outils039;

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('alarmes_035') || ! $this->aRole($roles, ['direction', 'intervenant'])) {
            return [];
        }
        $els = [];
        $maintenant = now();
        foreach (DB::table('alarmes_035 as al')->join('abonnes_alarme_035 as ab', 'ab.id', '=', 'al.abonne_id')->join('sites_clients as s', 's.id', '=', 'ab.site_client_id')
            ->where('al.societe_id', $societe)->where('al.statut', 'nouvelle')->orderBy('al.priorite')->orderBy('al.recu_le')->limit(30)
            ->get(['al.id', 'al.type', 'al.zone', 'al.priorite', 'al.recu_le', 'al.delai_cible_secondes', 'ab.numero_abonne', 's.nom as site']) as $a) {
            $attente = $maintenant->timestamp - Carbon::parse($a->recu_le)->timestamp;
            $horsDelai = $attente > (int) $a->delai_cible_secondes;
            $els[] = $this->element('alarme-nouvelle-'.$a->id, 3, 'Alarme à prendre en charge'.($horsDelai ? ' — HORS DÉLAI' : ''),
                (CatalogueAlarmes035::TYPES[$a->type] ?? $a->type).($a->zone ? ' ('.$a->zone.')' : '').' — '.$a->site.' ('.$a->numero_abonne.') — reçue à '.Carbon::parse($a->recu_le)->format('H:i'),
                route('operations.alarmes.show', $a->id, false), $a->recu_le, true);
        }

        return $els;
    }
}
```

### FILE: app/Services/Notifications039/FournisseurInterventions.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use App\Support\CatalogueAlarmes035;
use Illuminate\Support\Facades\DB;

/** Demandes d'intervention entre sociétés : côté prestataire (à traiter) et côté demandeur (réponses). */
final class FournisseurInterventions implements FournisseurNotifications039
{
    use Outils039;

    private const LIBELLES = ['acceptee' => 'Intervention acceptée', 'sur_place' => 'Équipe sur place', 'terminee' => 'Mission terminée', 'refusee' => 'Intervention refusée'];

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('demandes_intervention_037')) {
            return [];
        }
        $els = [];
        if ($this->aRole($roles, ['stock', 'direction'])) {
            foreach (DB::table('demandes_intervention_037 as d')->join('alarmes_035 as al', 'al.id', '=', 'd.alarme_id')->join('abonnes_alarme_035 as ab', 'ab.id', '=', 'al.abonne_id')
                ->join('sites_clients as s', 's.id', '=', 'ab.site_client_id')->join('societes as so', 'so.id', '=', 'd.societe_id')
                ->join('mandats_service_024 as m', static function ($j): void {
                    $j->on('m.societe_cliente_id', '=', 'd.societe_id')->on('m.societe_prestataire_id', '=', 'd.societe_prestataire_id')->where('m.service', 'intervention')->where('m.actif', 1);
                })->where('d.societe_prestataire_id', $societe)->where('d.statut', 'demandee')->orderBy('al.priorite')->orderBy('d.demandee_le')->limit(30)
                ->get(['d.id', 'd.demandee_le', 'al.type', 'al.priorite', 's.nom as site', 's.adresse', 's.ville', 'so.nom as demandeur']) as $d) {
                $els[] = $this->element('interv-demande-'.$d->id, (int) $d->priorite <= 2 ? 3 : 2, 'Intervention demandée par '.$d->demandeur,
                    (CatalogueAlarmes035::TYPES[$d->type] ?? $d->type).' — '.$d->site.', '.trim($d->adresse.' '.$d->ville), route('operations.garde.interventions', [], false), $d->demandee_le, true);
            }
        }
        foreach (DB::table('demandes_intervention_037 as d')->join('societes as p', 'p.id', '=', 'd.societe_prestataire_id')->where('d.societe_id', $societe)->where('d.demandee_par', $userId)
            ->whereIn('d.statut', array_keys(self::LIBELLES))->where('d.updated_at', '>=', now()->subDays(2))->orderByDesc('d.updated_at')->limit(10)
            ->get(['d.id', 'd.alarme_id', 'd.statut', 'd.delai_estime_minutes', 'd.motif', 'd.updated_at', 'p.nom as prestataire']) as $d) {
            $detail = match ($d->statut) {
                'acceptee' => 'arrivée estimée dans '.$d->delai_estime_minutes.' min',
                'refusee' => (string) $d->motif,
                default => '',
            };
            $els[] = $this->element('interv-'.$d->id.'-'.$d->statut, $d->statut === 'refusee' ? 3 : 1, self::LIBELLES[$d->statut].' — alarme n° '.$d->alarme_id, $d->prestataire.($detail !== '' ? ' : '.$detail : ''),
                route('operations.alarmes.show', $d->alarme_id, false), $d->updated_at, false);
        }

        return $els;
    }
}
```

### FILE: app/Services/Notifications039/FournisseurRh.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use App\Services\CongesRh034;
use Illuminate\Support\Facades\DB;

final class FournisseurRh implements FournisseurNotifications039
{
    use Outils039;

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('conges_034', 'salaries_034')) {
            return [];
        }
        $els = [];
        if ($this->aRole($roles, ['direction'])) {
            foreach (DB::table('conges_034 as c')->join('salaries_034 as s', 's.id', '=', 'c.salarie_id')->where('c.societe_id', $societe)->where('c.statut', 'demande')->orderBy('c.debut')->limit(30)
                ->get(['c.id', 'c.type', 'c.debut', 'c.fin', 'c.jours', 'c.created_at', 's.nom', 's.prenom']) as $c) {
                $els[] = $this->element('conge-a-decider-'.$c->id, 2, 'Demande de congé à décider', $c->prenom.' '.$c->nom.' — '.(CongesRh034::TYPES[$c->type] ?? $c->type).' du '.$this->jma($c->debut).' au '.$this->jma($c->fin).' ('.rtrim(rtrim(number_format((float) $c->jours, 1, ',', ''), '0'), ',').' j)',
                    route('rh.conges', ['statut' => 'demande'], false), $c->created_at, true);
            }
        }
        if ($this->aRole($roles, ['direction', 'juridique'])) {
            $limite = now()->addDays(30)->toDateString();
            foreach (DB::table('salaries_034')->where('societe_id', $societe)->where('statut', '!=', 'sorti')->whereNotNull('date_fin_contrat')->where('date_fin_contrat', '<=', $limite)->orderBy('date_fin_contrat')->limit(30)
                ->get(['id', 'nom', 'prenom', 'type_contrat', 'date_fin_contrat']) as $s) {
                $jours = (int) now()->startOfDay()->diffInDays(\Illuminate\Support\Carbon::parse($s->date_fin_contrat)->startOfDay(), false);
                $els[] = $this->element('rh-contrat-'.$s->id.'-'.$s->date_fin_contrat, $jours <= 7 ? 3 : 2, $jours < 0 ? 'Contrat échu' : 'Contrat bientôt à échéance',
                    $s->prenom.' '.$s->nom.' — '.strtoupper((string) $s->type_contrat).' jusqu’au '.$this->jma($s->date_fin_contrat), route('rh.index', [], false), $s->date_fin_contrat, true);
            }
        }

        return $els;
    }
}
```

### FILE: app/Services/Notifications039/FournisseurVehicules.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use Illuminate\Support\Facades\DB;

final class FournisseurVehicules implements FournisseurNotifications039
{
    use Outils039;

    private const ECHEANCES = ['assurance_jusqu_au' => 'Assurance', 'visite_technique_jusqu_au' => 'Visite technique', 'entretien_prevu_le' => 'Entretien'];

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('vehicules_033') || ! $this->aRole($roles, ['direction', 'stock'])) {
            return [];
        }
        $els = [];
        $aujourdhui = now()->startOfDay();
        $limite = now()->addDays(30)->toDateString();
        foreach (DB::table('vehicules_033')->where('societe_id', $societe)->where('statut', '!=', 'retire')->orderBy('libelle')->get(['id', 'immatriculation', 'libelle', 'assurance_jusqu_au', 'visite_technique_jusqu_au', 'entretien_prevu_le']) as $v) {
            foreach (self::ECHEANCES as $champ => $libelle) {
                if ($v->{$champ} === null || (string) $v->{$champ} > $limite) {
                    continue;
                }
                $jours = (int) $aujourdhui->diffInDays(\Illuminate\Support\Carbon::parse((string) $v->{$champ})->startOfDay(), false);
                $els[] = $this->element('veh-'.$v->id.'-'.$champ.'-'.$v->{$champ}, $jours < 0 ? 3 : ($jours <= 7 ? 2 : 1), $libelle.($jours < 0 ? ' échue' : ' à renouveler'),
                    $v->immatriculation.' — '.$v->libelle.' : '.($jours < 0 ? 'échue depuis le ' : 'échéance le ').$this->jma($v->{$champ}), route('operations.garde.vehicules', [], false), $v->{$champ}, true);
            }
        }

        return array_slice($els, 0, 40);
    }
}
```

### FILE: app/Services/Notifications039/FournisseurCommissions.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

use Illuminate\Support\Facades\DB;

final class FournisseurCommissions implements FournisseurNotifications039
{
    use Outils039;

    public function elements(int $userId, array $roles, int $societe): array
    {
        if (! $this->tables('commissions_036') || ! $this->aRole($roles, ['direction', 'comptable'])) {
            return [];
        }
        $r = DB::table('commissions_036')->where('societe_id', $societe)->where('statut', 'a_payer')->selectRaw('COUNT(*) AS n, COALESCE(SUM(montant), 0) AS total, MIN(calculee_le) AS depuis')->first();
        if ((int) $r->n === 0) {
            return [];
        }

        return [$this->element('commissions-a-payer', 1, 'Commissions d’apporteurs à payer', (int) $r->n.' commission(s) pour '.$this->mga($r->total), route('commercial.apporteurs.commissions', ['statut' => 'a_payer'], false), $r->depuis, true)];
    }
}
```

### FILE: app/Services/Notifications039.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Services\Notifications039\FournisseurAchats;
use App\Services\Notifications039\FournisseurAlarmes;
use App\Services\Notifications039\FournisseurCommissions;
use App\Services\Notifications039\FournisseurInterventions;
use App\Services\Notifications039\FournisseurNotifications039;
use App\Services\Notifications039\FournisseurRh;
use App\Services\Notifications039\FournisseurVehicules;
use App\Support\SocieteActive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Centre de notifications. Les éléments sont calculés à partir de l'état des données (voir FournisseurNotifications039) : ce qui est
 * « à traiter » reste affiché tant que ce n'est pas réglé, les informations disparaissent une fois lues (ou après leur durée de vie).
 * Seuls les membres directs d'une société reçoivent des notifications de cette société.
 */
final class Notifications039
{
    public const NIVEAUX = [1 => 'Information', 2 => 'Important', 3 => 'Urgent'];
    public const DUREE_VIE_INFO_JOURS = 14;
    public const CACHE_SECONDES = 15;

    /** @return list<class-string<FournisseurNotifications039>> */
    private function fournisseurs(): array
    {
        return [FournisseurAchats::class, FournisseurAlarmes::class, FournisseurInterventions::class, FournisseurRh::class, FournisseurVehicules::class, FournisseurCommissions::class];
    }

    /** @return list<string> */
    public function roles(int $userId, int $societe): array
    {
        return DB::table('user_societes')->where('user_id', $userId)->where('societe_id', $societe)->whereNull('mandat_id')->pluck('role')->map(fn ($r) => strtolower((string) $r))->unique()->values()->all();
    }

    /**
     * Éléments d'un utilisateur dans une société : urgents d'abord, puis par date décroissante. Les informations déjà lues ou trop
     * anciennes sont exclues.
     *
     * @return list<array{cle:string, niveau:int, titre:string, message:string, lien:string, date:string, actionnable:bool, societe_id:int}>
     */
    public function elements(int $userId, int $societe): array
    {
        $user = DB::table('users')->where('id', $userId)->where('actif', 1)->first(['id', 'acces_groupe']);
        if ($user === null || $user->acces_groupe !== 'aucun') {
            return [];
        }
        $roles = $this->roles($userId, $societe);
        if ($roles === []) {
            return [];
        }
        $els = [];
        foreach ($this->fournisseurs() as $classe) {
            foreach (app($classe)->elements($userId, $roles, $societe) as $e) {
                $els[] = $e + ['societe_id' => $societe];
            }
        }
        if ($els === []) {
            return [];
        }
        $lues = DB::table('notifications_lues_039')->where('user_id', $userId)->whereIn('cle', array_column($els, 'cle'))->pluck('cle')->flip();
        $limite = now()->subDays(self::DUREE_VIE_INFO_JOURS)->timestamp;
        $els = array_values(array_filter($els, static function (array $e) use ($lues, $limite): bool {
            if ($e['actionnable']) {
                return true;
            }

            return ! isset($lues[$e['cle']]) && ($e['date'] === '' || strtotime($e['date']) >= $limite);
        }));
        usort($els, static fn (array $a, array $b): int => [$b['niveau'], $b['date']] <=> [$a['niveau'], $a['date']]);

        return $els;
    }

    /** @return array{total:int, urgents:int} compteurs de la cloche (courte mise en cache pour alléger les pages et le rafraîchissement) */
    public function compter(User $user): array
    {
        try {
            $societe = SocieteActive::id($user);
        } catch (AuthorizationException) {
            return ['total' => 0, 'urgents' => 0];
        }

        return Cache::remember('notif039.'.$user->id.'.'.$societe, self::CACHE_SECONDES, function () use ($user, $societe): array {
            $els = $this->elements((int) $user->id, $societe);

            return ['total' => count($els), 'urgents' => count(array_filter($els, static fn (array $e): bool => $e['niveau'] === 3))];
        });
    }

    public function marquerLue(User $user, string $cle): void
    {
        $cle = mb_substr(trim($cle), 0, 120);
        if ($cle === '') {
            return;
        }
        DB::table('notifications_lues_039')->updateOrInsert(['user_id' => $user->id, 'cle' => $cle], ['lue_le' => now()]);
        $this->oublier($user);
    }

    /** Marque comme lues toutes les informations affichées (jamais les éléments « à traiter »). */
    public function toutLire(User $user, int $societe): int
    {
        $n = 0;
        foreach ($this->elements((int) $user->id, $societe) as $e) {
            if (! $e['actionnable']) {
                DB::table('notifications_lues_039')->updateOrInsert(['user_id' => $user->id, 'cle' => $e['cle']], ['lue_le' => now()]);
                $n++;
            }
        }
        $this->oublier($user);

        return $n;
    }

    private function oublier(User $user): void
    {
        try {
            Cache::forget('notif039.'.$user->id.'.'.SocieteActive::id($user));
        } catch (AuthorizationException) {
            // société active non autorisée : rien à oublier
        }
    }
}
```

### FILE: app/Services/EnvoiNotifications039.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Mail\NotificationsFortitude039;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Envoi par e-mail : pour chaque utilisateur qui l'a activé, un seul message regroupant les nouveaux éléments de ses sociétés, au niveau
 * minimal choisi. Un élément n'est envoyé qu'une fois. Un échec d'envoi ne marque rien (nouvel essai à la prochaine exécution) et
 * n'empêche jamais les autres utilisateurs d'être servis. Les adresses de test (.test) ne reçoivent rien.
 */
final class EnvoiNotifications039
{
    public const MAX_PAR_MESSAGE = 20;

    /** @return array{courriels:int, elements:int, ignores:int, echecs:int} */
    public function envoyer(): array
    {
        $r = ['courriels' => 0, 'elements' => 0, 'ignores' => 0, 'echecs' => 0];
        $notifications = app(Notifications039::class);
        $utilisateurs = DB::table('preferences_notifications_039 as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.email_actif', 1)->where('u.actif', 1)->where('u.acces_groupe', 'aucun')
            ->get(['u.id', 'u.nom', 'u.email', 'p.niveau_email']);
        foreach ($utilisateurs as $u) {
            if (! $this->adresseValide((string) $u->email)) {
                $r['ignores']++;
                continue;
            }
            $items = [];
            foreach (DB::table('user_societes as us')->join('societes as s', 's.id', '=', 'us.societe_id')->where('us.user_id', $u->id)->whereNull('us.mandat_id')->where('s.actif', 1)
                ->distinct()->orderBy('s.nom')->get(['s.id', 's.nom']) as $societe) {
                foreach ($notifications->elements((int) $u->id, (int) $societe->id) as $e) {
                    if ($e['niveau'] >= (int) $u->niveau_email) {
                        $items[] = $e + ['societe_nom' => $societe->nom];
                    }
                }
            }
            if ($items === []) {
                continue;
            }
            $deja = DB::table('notifications_envoyees_039')->where('user_id', $u->id)->where('canal', 'email')->whereIn('cle', array_column($items, 'cle'))->pluck('cle')->flip();
            $nouveaux = array_slice(array_values(array_filter($items, static fn (array $e): bool => ! isset($deja[$e['cle']]))), 0, self::MAX_PAR_MESSAGE);
            if ($nouveaux === []) {
                continue;
            }
            try {
                Mail::to((string) $u->email)->send(new NotificationsFortitude039((string) $u->nom, array_map(static fn (array $e): array => ['titre' => $e['titre'], 'message' => $e['message'], 'niveau' => $e['niveau'],
                    'societe' => $e['societe_nom'], 'url' => url($e['lien'])], $nouveaux)));
            } catch (\Throwable $e) {
                report($e);
                $r['echecs']++;
                continue;
            }
            foreach ($nouveaux as $e) {
                DB::table('notifications_envoyees_039')->updateOrInsert(['user_id' => $u->id, 'cle' => $e['cle'], 'canal' => 'email'], ['envoye_le' => now()]);
            }
            $r['courriels']++;
            $r['elements'] += count($nouveaux);
        }

        return $r;
    }

    private function adresseValide(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with(strtolower($email), '.test') && ! str_ends_with(strtolower($email), '.invalid');
    }
}
```

### FILE: app/Mail/NotificationsFortitude039.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Résumé de notifications envoyé par e-mail (texte simple, lisible sur téléphone). */
final class NotificationsFortitude039 extends Mailable
{
    /** @param list<array{titre:string, message:string, niveau:int, societe:string, url:string}> $elements */
    public function __construct(public readonly string $nom, public readonly array $elements)
    {
    }

    public function envelope(): Envelope
    {
        $urgents = count(array_filter($this->elements, static fn (array $e): bool => $e['niveau'] === 3));
        $n = count($this->elements);

        return new Envelope(subject: 'Fortitude : '.$n.' notification'.($n > 1 ? 's' : '').($urgents > 0 ? ' dont '.$urgents.' urgente'.($urgents > 1 ? 's' : '') : ''));
    }

    public function content(): Content
    {
        return new Content(text: 'notifications039.mail');
    }
}
```

### FILE: app/Console/Commands/EnvoyerNotifications039.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\EnvoiNotifications039;
use Illuminate\Console\Command;

final class EnvoyerNotifications039 extends Command
{
    protected $signature = 'fortitude:notifications-envoyer';
    protected $description = 'Envoie par e-mail les nouvelles notifications aux utilisateurs qui l\'ont activé (planifiée chaque minute).';

    public function handle(EnvoiNotifications039 $envoi): int
    {
        $r = $envoi->envoyer();
        $this->info($r['courriels'].' e-mail(s) envoyé(s) pour '.$r['elements'].' notification(s) ; '.$r['ignores'].' adresse(s) ignorée(s) ; '.$r['echecs'].' échec(s).');

        return $r['echecs'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
```

### FILE: app/Http/Controllers/NotificationsController039.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Notifications039;
use App\Support\SocieteActive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class NotificationsController039 extends Controller
{
    public function index(Request $request, Notifications039 $notifications): View
    {
        $user = $request->user();
        try {
            $societe = SocieteActive::id($user);
            $elements = $notifications->elements((int) $user->id, $societe);
        } catch (AuthorizationException) {
            $elements = [];
        }

        return view('notifications039.index', ['elements' => $elements, 'niveaux' => Notifications039::NIVEAUX, 'maintenant' => now()]);
    }

    public function compteur(Request $request, Notifications039 $notifications): JsonResponse
    {
        return response()->json($notifications->compter($request->user()))->header('Cache-Control', 'no-store');
    }

    public function lire(Request $request, Notifications039 $notifications): RedirectResponse
    {
        $data = $request->validate(['cle' => ['required', 'string', 'max:120']]);
        $notifications->marquerLue($request->user(), $data['cle']);

        return redirect()->route('notifications.index');
    }

    public function toutLire(Request $request, Notifications039 $notifications): RedirectResponse
    {
        $user = $request->user();
        try {
            $n = $notifications->toutLire($user, SocieteActive::id($user));
        } catch (AuthorizationException) {
            $n = 0;
        }

        return redirect()->route('notifications.index')->with('succes', $n > 0 ? $n.' information(s) marquée(s) comme lue(s).' : 'Aucune information à marquer comme lue.');
    }

    public function preferences(Request $request): View
    {
        $p = DB::table('preferences_notifications_039')->where('user_id', $request->user()->id)->first();
        $email = (string) $request->user()->email;

        return view('notifications039.preferences', ['emailActif' => $p !== null && (bool) $p->email_actif, 'niveau' => $p === null ? 2 : (int) $p->niveau_email, 'niveaux' => Notifications039::NIVEAUX, 'email' => $email,
            'adresseUtilisable' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with(strtolower($email), '.test') && ! str_ends_with(strtolower($email), '.invalid')]);
    }

    public function enregistrerPreferences(Request $request): RedirectResponse
    {
        $data = $request->validate(['niveau_email' => ['required', 'integer', 'between:1,3']]);
        DB::table('preferences_notifications_039')->updateOrInsert(['user_id' => $request->user()->id], ['email_actif' => $request->boolean('email_actif') ? 1 : 0, 'niveau_email' => (int) $data['niveau_email'], 'updated_at' => now()]);

        return redirect()->route('notifications.preferences')->with('succes', 'Préférences enregistrées.');
    }
}
```

### FILE: routes/notifications039.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\NotificationsController039 as Notifications;
use App\Http\Middleware\VerifierMfaFortitude;
use Illuminate\Support\Facades\Route;

// Chargé par Notifications039ServiceProvider avec le groupe « web ». Accessible à tout compte connecté, y compris les demandeurs d'achat.
Route::middleware(['auth', VerifierMfaFortitude::class, 'throttle:120,1,notif039'])->prefix('notifications')->name('notifications.')->group(function (): void {
    Route::get('/', [Notifications::class, 'index'])->name('index');
    Route::get('/compteur', [Notifications::class, 'compteur'])->name('compteur');
    Route::post('/lire', [Notifications::class, 'lire'])->name('lire');
    Route::post('/tout-lire', [Notifications::class, 'toutLire'])->name('tout-lire');
    Route::get('/preferences', [Notifications::class, 'preferences'])->name('preferences');
    Route::post('/preferences', [Notifications::class, 'enregistrerPreferences'])->name('preferences.enregistrer');
});
```

### FILE: app/Providers/Notifications039ServiceProvider.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Notifications (039) : routes, et envoi des e-mails planifié chaque minute (php artisan schedule:run ou schedule:work). */
final class Notifications039ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached() && is_file(base_path('routes/notifications039.php'))) {
            Route::middleware('web')->group(base_path('routes/notifications039.php'));
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('fortitude:notifications-envoyer')->everyMinute()->withoutOverlapping(10);
        });
    }
}
```

### FILE: bootstrap/providers.php | MODE: replace
```php
<?php

use App\Providers\AppServiceProvider;

// Seuls les fournisseurs de services dont la classe existe sont chargés : une livraison non encore appliquée n'empêche pas les autres.
return array_values(array_filter([
    AppServiceProvider::class,
    \App\Providers\Gardiennage030ServiceProvider::class,
    \App\Providers\Exploitation028ServiceProvider::class,
    \App\Providers\Groupe032ServiceProvider::class,
    \App\Providers\Rh034ServiceProvider::class,
    \App\Providers\Alarmes035ServiceProvider::class,
    \App\Providers\Apporteurs036ServiceProvider::class,
    \App\Providers\Interventions037ServiceProvider::class,
    \App\Providers\Achats038ServiceProvider::class,
    \App\Providers\Notifications039ServiceProvider::class,
], static fn (string $classe): bool => class_exists($classe)));
```

### FILE: app/Http/Middleware/ConfinerDemandeur038.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\AccesAchats038;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un compte « demandeur » (coursier, responsable d'agence) n'a accès qu'aux demandes d'achat : toute autre page le renvoie vers
 * « Demandes d'achat ». Le blocage se fait ici, pour toutes les routes, afin qu'aucune page ne l'oublie.
 */
final class ConfinerDemandeur038
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! AccesAchats038::demandeurLimite($user)) {
            return $next($request);
        }
        if ($request->routeIs('achats.*', 'notifications.*', 'mfa.*', 'compte032.*', 'deconnexion', 'connexion')) {
            return $next($request);
        }
        if ($request->expectsJson()) {
            abort(403);
        }

        return redirect()->route('achats.index');
    }
}
```

### FILE: resources/views/notifications039/index.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Notifications')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php $couleurs = [3 => 'x30-alerte', 2 => 'x30-note-alerte', 1 => '']; @endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Notifications</h1>
        <p class="x28-actions"><form method="POST" action="{{ route('notifications.tout-lire') }}" class="x28-inline" style="display:inline">@csrf<button type="submit">Marquer les informations comme lues</button></form>
            <a class="x28-bouton" href="{{ route('notifications.preferences') }}">Préférences (e-mail)</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    <p class="x28-note">Les éléments « à traiter » restent affichés tant que la situation n’est pas réglée. Les informations disparaissent quand vous les marquez comme lues.</p>
    @forelse($elements as $e)
        <section class="x28-panel" style="margin-bottom:.6rem">
            <p><span class="x28-statut {{ $couleurs[$e['niveau']] }}">{{ $niveaux[$e['niveau']] }}</span> <strong>{{ $e['titre'] }}</strong>
                @if($e['actionnable'])<small>· à traiter</small>@endif</p>
            <p>{{ $e['message'] }}</p>
            <p><small>{{ $e['date'] !== '' ? \Illuminate\Support\Carbon::parse($e['date'])->locale('fr')->diffForHumans() : '' }}</small>
                <a class="x28-bouton" href="{{ $e['lien'] }}">Ouvrir</a>
                @unless($e['actionnable'])<form method="POST" action="{{ route('notifications.lire') }}" class="x28-inline" style="display:inline">@csrf<input type="hidden" name="cle" value="{{ $e['cle'] }}"><button type="submit">Marquer comme lu</button></form>@endunless</p>
        </section>
    @empty
        <section class="x28-panel"><p>Rien à signaler : tout est à jour.</p></section>
    @endforelse
</main>
@endsection
```

### FILE: resources/views/notifications039/preferences.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Préférences de notification')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Préférences de notification</h1><p class="x28-actions"><a class="x28-bouton" href="{{ route('notifications.index') }}">Notifications</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <p>La cloche en haut de l’écran est toujours active. Vous pouvez en plus recevoir un e-mail résumant les nouveautés (un seul message regroupé, jamais deux fois la même notification).</p>
        @unless($adresseUtilisable)<p class="x28-err">Votre adresse « {{ $email }} » n’est pas une adresse e-mail utilisable : aucun e-mail ne sera envoyé.</p>@endunless
        <form method="POST" action="{{ route('notifications.preferences.enregistrer') }}" class="x28-bloc">@csrf
            <label><input type="checkbox" name="email_actif" value="1" @checked(old('email_actif', $emailActif))> Recevoir les notifications par e-mail à {{ $email }}</label>
            <label>Niveau minimal<select name="niveau_email">@foreach($niveaux as $k => $l)<option value="{{ $k }}" @selected((int) old('niveau_email', $niveau) === $k)>{{ $l }}{{ $k === 3 ? ' seulement' : ($k === 2 ? ' et urgent' : ' (tout)') }}</option>@endforeach</select></label>
            <p><button type="submit" class="x28-bouton">Enregistrer</button></p>
        </form>
    </section>
</main>
@endsection
```

### FILE: resources/views/notifications039/cloche.blade.php | MODE: create
```blade
@auth
@php $n039 = app(\App\Services\Notifications039::class)->compter(auth()->user()); @endphp
<a id="cloche039" class="button-link" href="{{ route('notifications.index') }}" data-url="{{ route('notifications.compteur') }}" data-urgents="{{ $n039['urgents'] }}" aria-label="Notifications : {{ $n039['total'] }}" title="Notifications" style="position:relative">
    <span aria-hidden="true">🔔</span><span id="cloche039-compteur" style="{{ $n039['total'] > 0 ? 'display:inline-block' : 'display:none' }};min-width:1.2em;padding:0 .35em;margin-left:.25em;border-radius:1em;color:#fff;font-size:.8em;text-align:center;background:{{ $n039['urgents'] > 0 ? '#c0392b' : '#d68910' }}">{{ $n039['total'] }}</span>
</a>
<script>
(function () {
    var c = document.getElementById('cloche039'); if (!c) { return; }
    var badge = document.getElementById('cloche039-compteur'), url = c.getAttribute('data-url'), last = parseInt(c.getAttribute('data-urgents'), 10) || 0, titre = document.title.replace(/^\(\d+\)\s*/, '');
    function bip() { try { var a = new (window.AudioContext || window.webkitAudioContext)(), o = a.createOscillator(), g = a.createGain(); o.connect(g); g.connect(a.destination); o.type = 'square'; o.frequency.value = 880; g.gain.value = 0.05; o.start(); setTimeout(function () { o.stop(); a.close(); }, 350); } catch (e) {} }
    function maj(d) {
        badge.textContent = d.total; badge.style.display = d.total > 0 ? 'inline-block' : 'none'; badge.style.background = d.urgents > 0 ? '#c0392b' : '#d68910';
        c.setAttribute('aria-label', 'Notifications : ' + d.total); document.title = (d.total > 0 ? '(' + d.total + ') ' : '') + titre;
        if (d.urgents > last) { bip(); } last = d.urgents;
    }
    function poll() { fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) { if (d) { maj(d); } }).catch(function () {}); }
    setInterval(poll, 30000); document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } });
})();
</script>
@endauth
```

### FILE: resources/views/notifications039/mail.blade.php | MODE: create
```blade
Bonjour {{ $nom }},

Voici ce qui demande votre attention dans Fortitude :

@foreach($elements as $e)
- {{ $e['niveau'] === 3 ? '[URGENT] ' : ($e['niveau'] === 2 ? '[Important] ' : '') }}{{ $e['titre'] }} ({{ $e['societe'] }})
  {{ $e['message'] }}
  {{ $e['url'] }}
@endforeach

Vous recevez ce message parce que les notifications par e-mail sont activées sur votre compte.
Pour les régler ou les désactiver : {{ url('/notifications/preferences') }}
```

### FILE: tests/Feature/Notifications039FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\NotificationsFortitude039;
use App\Models\User;
use App\Services\AbonnesAlarme035;
use App\Services\Alarmes035;
use App\Services\CongesRh034;
use App\Services\DemandesAchat038;
use App\Services\DemandeursAchat038;
use App\Services\EnvoiNotifications039;
use App\Services\InterventionsSentinel037;
use App\Services\MandatsService024;
use App\Services\Notifications039;
use App\Services\SalariesRh034;
use App\Services\VehiculesGarde033;
use App\Services\AgentsGarde030;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\FixturesExploitation028;
use Tests\TestCase;

final class Notifications039FeatureTest extends TestCase
{
    use FixturesExploitation028;

    private Notifications039 $notif;
    private User $coursier;
    private User $operateur;
    private User $juridique;
    private User $sentinelStock;
    private int $abonne;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
        $this->preparerBase('039');
        $this->notif = app(Notifications039::class);
        $this->coursier = $this->membre('lecteur', $this->a);
        $this->operateur = $this->membre('intervenant', $this->a);
        $this->juridique = $this->membre('juridique', $this->a);
        $this->sentinelStock = $this->membre('stock', $this->p, $this->p);
        $this->connecter($this->direction, $this->a);
        app(DemandeursAchat038::class)->ajouter($this->direction, $this->coursier->id, null);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    /** @return list<string> */
    private function cles(User $u, ?int $societe = null): array
    {
        return array_column($this->notif->elements((int) $u->id, $societe ?? $this->a), 'cle');
    }

    private function element(User $u, string $debutCle, ?int $societe = null): ?array
    {
        foreach ($this->notif->elements((int) $u->id, $societe ?? $this->a) as $e) {
            if (str_starts_with($e['cle'], $debutCle)) {
                return $e;
            }
        }

        return null;
    }

    private function demandeAchat(array $sur = []): int
    {
        $this->connecter($this->coursier, $this->a);

        return app(DemandesAchat038::class)->creer($this->coursier, $sur + ['objet' => 'Cartouches d’encre', 'montant_estime' => '120000']);
    }

    private function abonne(): int
    {
        if (isset($this->abonne)) {
            return $this->abonne;
        }
        $client = $this->nouveauClient($this->a, 'Hôtel Soleil');
        $site = $this->nouveauSite($this->a, $client, 'Hôtel Soleil — réception');
        $this->connecter($this->direction, $this->a);

        return $this->abonne = (int) app(AbonnesAlarme035::class)->creer($this->direction, ['site_client_id' => $site, 'numero_abonne' => 'AB-039'])->id;
    }

    private function alarme(string $type = 'intrusion', int $minutes = 1): int
    {
        $abonne = $this->abonne();
        $this->connecter($this->operateur, $this->a);

        return (int) app(Alarmes035::class)->recevoir($this->operateur, ['abonne_id' => $abonne, 'type' => $type, 'recu_le' => now()->subMinutes($minutes)->format('Y-m-d H:i:s')])->id;
    }

    // ---------------------------------------------------------------- achats

    public function test_achats_direction_demandeur_et_verification(): void
    {
        $normale = $this->demandeAchat(['objet' => 'Papier A4']);
        $urgente = $this->demandeAchat(['objet' => 'Pneu moto', 'urgence' => 'urgente']);
        $cles = $this->cles($this->direction);
        self::assertSame(['achat-a-valider-'.$urgente, 'achat-a-valider-'.$normale], $cles, 'l’urgente d’abord');
        self::assertSame([3, 2], [$this->element($this->direction, 'achat-a-valider-'.$urgente)['niveau'], $this->element($this->direction, 'achat-a-valider-'.$normale)['niveau']]);
        foreach ([$this->comptable, $this->stock, $this->coursier, $this->operateur] as $autre) {
            self::assertSame([], $this->cles($autre), 'seule la direction valide');
        }

        $this->connecter($this->direction, $this->a);
        app(DemandesAchat038::class)->approuver($this->direction, $normale, '100000');
        app(DemandesAchat038::class)->refuser($this->direction, $urgente, 'Budget épuisé');
        self::assertSame([], $this->cles($this->direction));
        $autorise = $this->element($this->coursier, 'achat-autorise-');
        self::assertSame([1, true], [$autorise['niveau'], $autorise['actionnable']]);
        self::assertStringContainsString('100 000 MGA', $autorise['message']);
        $refus = $this->element($this->coursier, 'achat-refusee-');
        self::assertSame([2, false], [$refus['niveau'], $refus['actionnable']]);
        self::assertStringContainsString('Budget épuisé', $refus['message']);

        $this->notif->marquerLue($this->coursier, $refus['cle']);
        self::assertNull($this->element($this->coursier, 'achat-refusee-'), 'une information lue disparaît');
        self::assertNotNull($this->element($this->coursier, 'achat-autorise-'), 'un élément à traiter ne disparaît pas parce qu’on l’a lu');
        $this->notif->marquerLue($this->coursier, $autorise['cle']);
        self::assertNotNull($this->element($this->coursier, 'achat-autorise-'));

        DB::table('demandes_achat_038')->where('id', $normale)->update(['valide_jusqu_au' => now()->addDays(2)->toDateString()]);
        self::assertSame(2, $this->element($this->coursier, 'achat-autorise-')['niveau'], 'proche de l’expiration');
        DB::table('demandes_achat_038')->where('id', $normale)->update(['valide_jusqu_au' => now()->subDay()->toDateString()]);
        self::assertNull($this->element($this->coursier, 'achat-autorise-'), 'autorisation expirée');
        DB::table('demandes_achat_038')->where('id', $normale)->update(['valide_jusqu_au' => now()->addDays(10)->toDateString()]);

        $this->connecter($this->coursier, $this->a);
        app(DemandesAchat038::class)->acheter($this->coursier, $normale, ['montant_reel' => '90000', 'reference_piece' => 'FAC-1']);
        self::assertNull($this->element($this->coursier, 'achat-autorise-'));
        foreach ([$this->direction, $this->comptable] as $verificateur) {
            self::assertSame([1], [$this->element($verificateur, 'achat-a-verifier-')['niveau']]);
        }
        $depasse = $this->demandeAchat(['objet' => 'Réparation', 'montant_estime' => '50000']);
        $this->connecter($this->direction, $this->a);
        app(DemandesAchat038::class)->approuver($this->direction, $depasse, null);
        $this->connecter($this->coursier, $this->a);
        app(DemandesAchat038::class)->acheter($this->coursier, $depasse, ['montant_reel' => '60000', 'reference_piece' => 'FAC-2']);
        self::assertNotNull(collect($this->notif->elements((int) $this->direction->id, $this->a))->firstWhere('cle', 'achat-a-verifier-'.$depasse), 'la direction voit le dépassement');
        self::assertNull(collect($this->notif->elements((int) $this->comptable->id, $this->a))->firstWhere('cle', 'achat-a-verifier-'.$depasse), 'le comptable ne peut pas le vérifier');
        $this->connecter($this->direction, $this->a);
        app(DemandesAchat038::class)->verifier($this->direction, $normale);
        self::assertNull(collect($this->notif->elements((int) $this->comptable->id, $this->a))->firstWhere('cle', 'achat-a-verifier-'.$normale));
    }

    // ---------------------------------------------------------------- alarmes et interventions

    public function test_alarmes_a_prendre_en_charge_et_hors_delai(): void
    {
        $frais = $this->alarme('intrusion', 0);
        $e = $this->element($this->operateur, 'alarme-nouvelle-');
        self::assertSame([3, true, false], [$e['niveau'], $e['actionnable'], str_contains($e['titre'], 'HORS DÉLAI')]);
        self::assertSame($this->cles($this->operateur), $this->cles($this->direction));
        foreach ([$this->stock, $this->comptable, $this->coursier, $this->juridique] as $autre) {
            self::assertSame([], $this->cles($autre), 'seuls direction et intervenant sont alertés');
        }
        $retard = $this->alarme('panique', 10);
        $titres = array_column($this->notif->elements((int) $this->operateur->id, $this->a), 'titre', 'cle');
        self::assertStringContainsString('HORS DÉLAI', $titres['alarme-nouvelle-'.$retard]);
        self::assertStringNotContainsString('HORS DÉLAI', $titres['alarme-nouvelle-'.$frais]);

        $this->connecter($this->operateur, $this->a);
        app(Alarmes035::class)->prendreEnCharge($this->operateur, $frais);
        self::assertSame(['alarme-nouvelle-'.$retard], $this->cles($this->direction));
        self::assertSame([], $this->cles($this->directionB, $this->a), 'une autre société ne reçoit rien');
    }

    public function test_interventions_entre_societes(): void
    {
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $alarme = $this->alarme('intrusion', 3);
        $this->connecter($this->operateur, $this->a);
        app(Alarmes035::class)->prendreEnCharge($this->operateur, $alarme);
        $demande = app(InterventionsSentinel037::class)->demander($this->operateur, $alarme, $this->p, 'Vérifier le portail');

        $e = $this->element($this->sentinelStock, 'interv-demande-', $this->p);
        self::assertSame([3, true], [$e['niveau'], $e['actionnable']]);
        self::assertSame('interv-demande-'.$demande, $e['cle']);
        self::assertSame([], $this->cles($this->operateur, $this->p), 'l’équipe d’Aegis n’est pas destinataire côté Sentinel');
        DB::table('mandats_service_024')->where('societe_cliente_id', $this->a)->update(['actif' => 0]);
        self::assertSame([], $this->cles($this->sentinelStock, $this->p), 'mandat révoqué');
        DB::table('mandats_service_024')->where('societe_cliente_id', $this->a)->update(['actif' => 1]);

        $sentinelDirection = $this->membre('direction', $this->p, $this->p);
        $this->connecter($sentinelDirection, $this->p);
        $agent = app(AgentsGarde030::class)->creer($sentinelDirection, ['matricule' => 'AG-39', 'nom' => 'Rakoto', 'prenom' => 'Jean', 'date_entree' => '2025-01-01']);
        $this->connecter($this->sentinelStock, $this->p);
        app(InterventionsSentinel037::class)->accepter($this->sentinelStock, $demande, $agent->id, null, 15);
        self::assertSame([], $this->cles($this->sentinelStock, $this->p));
        $reponse = $this->element($this->operateur, 'interv-'.$demande.'-acceptee');
        self::assertSame([1, false], [$reponse['niveau'], $reponse['actionnable']]);
        self::assertStringContainsString('15 min', $reponse['message']);
        app(InterventionsSentinel037::class)->arrivee($this->sentinelStock, $demande);
        self::assertNull($this->element($this->operateur, 'interv-'.$demande.'-acceptee'), 'seul l’état courant est signalé');
        self::assertNotNull($this->element($this->operateur, 'interv-'.$demande.'-sur_place'));
    }

    public function test_refus_d_intervention_est_signale_comme_urgent(): void
    {
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'intervention');
        $alarme = $this->alarme('intrusion', 3);
        $this->connecter($this->operateur, $this->a);
        app(Alarmes035::class)->prendreEnCharge($this->operateur, $alarme);
        $demande = app(InterventionsSentinel037::class)->demander($this->operateur, $alarme, $this->p, null);
        $this->connecter($this->sentinelStock, $this->p);
        app(InterventionsSentinel037::class)->refuser($this->sentinelStock, $demande, 'Aucune équipe disponible');
        $e = $this->element($this->operateur, 'interv-'.$demande.'-refusee');
        self::assertSame([3, false], [$e['niveau'], $e['actionnable']]);
        self::assertStringContainsString('Aucune équipe disponible', $e['message']);
    }

    // ---------------------------------------------------------------- RH, véhicules, commissions

    public function test_rh_conges_et_contrats(): void
    {
        $this->connecter($this->juridique, $this->a);
        $rh = app(SalariesRh034::class);
        $s1 = $rh->creer($this->juridique, ['matricule' => 'S-1', 'nom' => 'Rasoa', 'prenom' => 'Marie', 'fonction' => 'Assistante', 'type_contrat' => 'cdd', 'date_entree' => now()->subMonths(5)->toDateString(), 'date_fin_contrat' => now()->addDays(5)->toDateString()]);
        $s2 = $rh->creer($this->juridique, ['matricule' => 'S-2', 'nom' => 'Rabe', 'prenom' => 'Paul', 'fonction' => 'Chauffeur', 'type_contrat' => 'cdd', 'date_entree' => now()->subMonths(5)->toDateString(), 'date_fin_contrat' => now()->addDays(20)->toDateString()]);
        $rh->creer($this->juridique, ['matricule' => 'S-3', 'nom' => 'Long', 'prenom' => 'Terme', 'fonction' => 'Agent', 'type_contrat' => 'cdd', 'date_entree' => now()->subMonths(5)->toDateString(), 'date_fin_contrat' => now()->addMonths(6)->toDateString()]);
        $niveaux = [];
        foreach ($this->notif->elements((int) $this->direction->id, $this->a) as $e) {
            if (str_starts_with($e['cle'], 'rh-contrat-')) {
                $niveaux[$e['cle']] = $e['niveau'];
            }
        }
        self::assertSame(['rh-contrat-'.$s1->id.'-'.$s1->date_fin_contrat => 3, 'rh-contrat-'.$s2->id.'-'.$s2->date_fin_contrat => 2], $niveaux);
        self::assertCount(2, array_filter($this->cles($this->juridique), fn ($c) => str_starts_with($c, 'rh-contrat-')));
        self::assertSame([], $this->cles($this->stock));
        DB::table('salaries_034')->where('id', $s2->id)->update(['statut' => 'sorti', 'date_sortie' => now()->toDateString()]);
        self::assertCount(1, array_filter($this->cles($this->direction), fn ($c) => str_starts_with($c, 'rh-contrat-')), 'un salarié sorti n’est plus signalé');

        $conge = app(CongesRh034::class)->demander($this->juridique, ['salarie_id' => $s1->id, 'type' => 'permission', 'debut' => now()->addDays(3)->toDateString(), 'fin' => now()->addDays(3)->toDateString()]);
        self::assertContains('conge-a-decider-'.$conge->id, $this->cles($this->direction));
        self::assertNotContains('conge-a-decider-'.$conge->id, $this->cles($this->juridique), 'seule la direction décide');
        $this->connecter($this->direction, $this->a);
        app(CongesRh034::class)->decider($this->direction, $conge->id, 'approuve', null);
        self::assertNotContains('conge-a-decider-'.$conge->id, $this->cles($this->direction));
    }

    public function test_vehicules_echeances(): void
    {
        $this->connecter($this->direction, $this->a);
        $svc = app(VehiculesGarde033::class);
        $v1 = $svc->creer($this->direction, ['immatriculation' => '1111 TAB', 'libelle' => 'Pick-up 1', 'type' => 'patrouille', 'kilometrage' => 100, 'assurance_jusqu_au' => now()->subDays(2)->toDateString(), 'visite_technique_jusqu_au' => now()->addDays(25)->toDateString()]);
        $v2 = $svc->creer($this->direction, ['immatriculation' => '2222 TAB', 'libelle' => 'Pick-up 2', 'type' => 'patrouille', 'kilometrage' => 100, 'assurance_jusqu_au' => now()->addDays(5)->toDateString()]);
        $retire = $svc->creer($this->direction, ['immatriculation' => '3333 TAB', 'libelle' => 'Retiré', 'type' => 'autre', 'kilometrage' => 0, 'assurance_jusqu_au' => now()->subDay()->toDateString()]);
        $svc->changerStatut($this->direction, $retire->id, 'retire');
        $niveaux = [];
        foreach ($this->notif->elements((int) $this->stock->id, $this->a) as $e) {
            if (str_starts_with($e['cle'], 'veh-')) {
                $niveaux[explode('-', $e['cle'])[1].'-'.explode('-', $e['cle'])[2]] = $e['niveau'];
            }
        }
        $attendu = [$v1->id.'-assurance_jusqu_au' => 3, $v1->id.'-visite_technique_jusqu_au' => 1, $v2->id.'-assurance_jusqu_au' => 2];
        ksort($attendu);
        ksort($niveaux);
        self::assertSame($attendu, $niveaux);
        self::assertArrayNotHasKey($retire->id.'-assurance_jusqu_au', $niveaux, 'le véhicule retiré n’apparaît pas');
        self::assertSame([], $this->cles($this->comptable));
        self::assertSame([], $this->cles($this->juridique));
    }

    public function test_commissions_a_payer(): void
    {
        $apporteur = DB::table('apporteurs_036')->insertGetId(['societe_id' => $this->a, 'code' => 'AP-1', 'nom' => 'Apporteur', 'type' => 'particulier', 'taux_commission' => '5.00', 'duree_mois' => 12]);
        $prospect = DB::table('prospects')->insertGetId(['societe_id' => $this->a, 'nom' => 'Prospect', 'statut' => 'qualifie']);
        $apport = DB::table('apports_036')->insertGetId(['societe_id' => $this->a, 'apporteur_id' => $apporteur, 'prospect_id' => $prospect, 'date_apport' => now()->subMonth()->toDateString(), 'taux_commission' => '5.00', 'duree_mois' => 12, 'statut' => 'actif', 'actif_flag' => 1]);
        self::assertSame([], $this->cles($this->direction));
        $client = $this->nouveauClient($this->a, 'Client commission');
        foreach ([1 => '100000.00', 2 => '200000.00'] as $n => $ht) {
            $facture = DB::table('factures')->insertGetId(['societe_id' => $this->a, 'client_id' => $client, 'numero' => 'F039-'.$n, 'date_facture' => now()->subDays(5)->toDateString(), 'montant_ht' => $ht, 'tva' => '0.00', 'delai_jours' => 30, 'origine' => 'facture']);
            DB::table('commissions_036')->insert(['societe_id' => $this->a, 'apport_id' => $apport, 'facture_id' => $facture, 'base_ht' => $ht, 'taux_commission' => '5.00', 'montant' => (string) ((float) $ht * 0.05), 'statut' => 'a_payer', 'calculee_le' => now()]);
        }
        foreach ([$this->direction, $this->comptable] as $u) {
            $e = $this->element($u, 'commissions-a-payer');
            self::assertStringContainsString('2 commission(s)', $e['message']);
            self::assertStringContainsString('15 000 MGA', $e['message']);
        }
        self::assertSame([], $this->cles($this->stock));
    }

    // ---------------------------------------------------------------- lecture, ordre, comptage

    public function test_lecture_duree_de_vie_et_comptage(): void
    {
        $refusee = $this->demandeAchat(['objet' => 'Achat refusé']);
        $encore = $this->demandeAchat(['objet' => 'Autre achat refusé']);
        $this->connecter($this->direction, $this->a);
        app(DemandesAchat038::class)->refuser($this->direction, $refusee, 'Non');
        app(DemandesAchat038::class)->refuser($this->direction, $encore, 'Pas maintenant');
        $a = $this->demandeAchat(['objet' => 'À valider par la direction']);
        self::assertSame(['total' => 2, 'urgents' => 0], $this->notif->compter($this->coursier));
        self::assertSame(['total' => 1, 'urgents' => 0], $this->notif->compter($this->direction));

        self::assertSame(2, $this->notif->toutLire($this->coursier, $this->a));
        self::assertSame(0, $this->notif->compter($this->coursier)['total'], 'le compteur se met à jour après la lecture');
        self::assertSame(1, $this->notif->compter($this->direction)['total'], 'tout lire ne touche pas les éléments à traiter');
        self::assertSame(0, $this->notif->toutLire($this->coursier, $this->a));

        DB::table('demandes_achat_038')->where('id', $a)->update(['statut' => 'refusee', 'decide_par' => $this->direction->id, 'decide_le' => now(), 'motif_decision' => 'Trop ancien', 'updated_at' => now()->subDays(20)]);
        self::assertSame([], $this->cles($this->coursier), 'une information de plus de 14 jours disparaît');
        self::assertSame(['total' => 0, 'urgents' => 0], $this->notif->compter($this->admin), 'accès groupe : pas de notifications');
        self::assertSame([], $this->cles($this->directionB));
    }

    public function test_ordre_urgent_d_abord(): void
    {
        $this->demandeAchat(['objet' => 'Normal']);
        $this->alarme('intrusion', 0);
        $this->demandeAchat(['objet' => 'Urgent', 'urgence' => 'urgente']);
        $niveaux = array_column($this->notif->elements((int) $this->direction->id, $this->a), 'niveau');
        $tries = $niveaux;
        rsort($tries);
        self::assertSame($tries, $niveaux);
        self::assertSame(['total' => 3, 'urgents' => 2], $this->notif->compter($this->direction));
    }

    // ---------------------------------------------------------------- écrans

    public function test_cloche_page_et_compteur_http(): void
    {
        \Illuminate\Support\Facades\Auth::forgetGuards(); // visiteur non connecté (setUp a connecté un utilisateur)
        $this->flushSession();
        $this->get('/notifications')->assertRedirect(route('connexion'));
        $this->getJson('/notifications/compteur')->assertUnauthorized();
        $this->demandeAchat(['objet' => 'Ruban adhésif', 'urgence' => 'urgente']);
        $page = $this->http($this->direction, $this->a)->get('/notifications')->assertOk();
        $page->assertSee('Demande d’achat à valider (urgente)')->assertSee('Ruban adhésif')->assertSee('Ouvrir')->assertSee('Urgent');
        $this->http($this->direction, $this->a)->get('/')->assertOk()->assertSee('cloche039', false);
        $json = $this->http($this->direction, $this->a)->getJson('/notifications/compteur')->assertOk()->assertExactJson(['total' => 1, 'urgents' => 1]);
        self::assertStringContainsString('no-store', (string) $json->headers->get('Cache-Control'));
        $this->http($this->stock, $this->a)->get('/notifications')->assertOk()->assertSee('Rien à signaler');
        $this->http($this->stock, $this->a)->getJson('/notifications/compteur')->assertExactJson(['total' => 0, 'urgents' => 0]);

        $this->connecter($this->direction, $this->a);
        $id = (int) DB::table('demandes_achat_038')->value('id');
        app(DemandesAchat038::class)->refuser($this->direction, $id, 'Pas de budget');
        $this->http($this->coursier, $this->a)->get('/notifications')->assertOk()->assertSee('Demande d’achat refusée')->assertSee('Marquer comme lu');
        $this->http($this->coursier, $this->a)->post('/notifications/lire', ['cle' => 'achat-refusee-'.$id])->assertRedirect(route('notifications.index'));
        $this->http($this->coursier, $this->a)->get('/notifications')->assertSee('Rien à signaler');
        $this->http($this->coursier, $this->a)->post('/notifications/lire', [])->assertSessionHasErrors('cle');
        $this->http($this->coursier, $this->a)->post('/notifications/tout-lire')->assertRedirect(route('notifications.index'));
    }

    public function test_le_demandeur_confine_garde_ses_notifications_et_la_cloche(): void
    {
        $this->http($this->coursier, $this->a)->get('/achats')->assertOk()->assertSee('cloche039', false);
        $this->http($this->coursier, $this->a)->get('/notifications')->assertOk();
        $this->http($this->coursier, $this->a)->get('/notifications/preferences')->assertOk();
        $this->http($this->coursier, $this->a)->get('/clients')->assertRedirect(route('achats.index'));
    }

    public function test_preferences_http(): void
    {
        $this->http($this->direction, $this->a)->get('/notifications/preferences')->assertOk()->assertSee('Recevoir les notifications par e-mail')->assertSee('n’est pas une adresse e-mail utilisable');
        $this->http($this->direction, $this->a)->post('/notifications/preferences', ['niveau_email' => '0'])->assertSessionHasErrors('niveau_email');
        $this->http($this->direction, $this->a)->post('/notifications/preferences', ['niveau_email' => '4'])->assertSessionHasErrors('niveau_email');
        $this->http($this->direction, $this->a)->post('/notifications/preferences', ['email_actif' => '1', 'niveau_email' => '3'])->assertRedirect(route('notifications.preferences'));
        $p = DB::table('preferences_notifications_039')->where('user_id', $this->direction->id)->first();
        self::assertSame([1, 3], [(int) $p->email_actif, (int) $p->niveau_email]);
        $this->http($this->direction, $this->a)->post('/notifications/preferences', ['niveau_email' => '2'])->assertRedirect();
        self::assertSame(0, (int) DB::table('preferences_notifications_039')->where('user_id', $this->direction->id)->value('email_actif'));
    }

    // ---------------------------------------------------------------- e-mail

    private function activerEmail(User $u, string $adresse, int $niveau = 2): void
    {
        DB::table('users')->where('id', $u->id)->update(['email' => $adresse]);
        DB::table('preferences_notifications_039')->updateOrInsert(['user_id' => $u->id], ['email_actif' => 1, 'niveau_email' => $niveau, 'updated_at' => now()]);
    }

    public function test_envoi_par_email_regroupe_sans_doublon(): void
    {
        Mail::fake();
        $this->activerEmail($this->direction, 'direction@entreprise.mg');
        $this->demandeAchat(['objet' => 'Pneu moto', 'urgence' => 'urgente']);
        $this->demandeAchat(['objet' => 'Papier A4']);
        $r = app(EnvoiNotifications039::class)->envoyer();
        self::assertSame([1, 2], [$r['courriels'], $r['elements']]);
        Mail::assertSent(NotificationsFortitude039::class, function (NotificationsFortitude039 $m): bool {
            $texte = $m->render();

            return $m->hasTo('direction@entreprise.mg') && count($m->elements) === 2 && $m->envelope()->subject === 'Fortitude : 2 notifications dont 1 urgente'
                && str_contains($texte, '[URGENT] Demande d’achat à valider (urgente)') && str_contains($texte, 'Pneu moto') && str_contains($texte, url('/achats'));
        });
        Mail::assertSentCount(1);
        self::assertSame(0, app(EnvoiNotifications039::class)->envoyer()['courriels'], 'rien de nouveau : aucun envoi');
        $this->demandeAchat(['objet' => 'Cartouches']);
        $r = app(EnvoiNotifications039::class)->envoyer();
        self::assertSame([1, 1], [$r['courriels'], $r['elements']], 'seul le nouvel élément est envoyé');
        Mail::assertSentCount(2);
    }

    public function test_envoi_niveau_minimal_adresses_et_preferences(): void
    {
        Mail::fake();
        $this->demandeAchat(['objet' => 'Achat normal']);
        $this->demandeAchat(['objet' => 'Achat urgent', 'urgence' => 'urgente']);
        $this->activerEmail($this->direction, 'direction@entreprise.mg', 3);
        $r = app(EnvoiNotifications039::class)->envoyer();
        self::assertSame([1, 1], [$r['courriels'], $r['elements']], 'niveau « urgent seulement »');

        $this->activerEmail($this->comptable, 'comptable@exemple.test');
        $this->activerEmail($this->juridique, 'juridique@exemple.invalid');
        self::assertSame(2, app(EnvoiNotifications039::class)->envoyer()['ignores'], 'les adresses de test ne reçoivent rien');
        DB::table('preferences_notifications_039')->where('user_id', $this->direction->id)->update(['email_actif' => 0, 'niveau_email' => 1]);
        $this->demandeAchat(['objet' => 'Troisième']);
        self::assertSame(0, app(EnvoiNotifications039::class)->envoyer()['courriels'], 'e-mail désactivé');
        $this->activerEmail($this->admin, 'groupe@entreprise.mg');
        self::assertSame(0, app(EnvoiNotifications039::class)->envoyer()['courriels'], 'accès groupe : aucun e-mail');
        Mail::assertSentCount(1);
    }

    public function test_un_echec_d_envoi_ne_marque_rien_et_n_arrete_personne(): void
    {
        config(['mail.default' => 'array']);
        app('mail.manager')->purge('array');
        $this->demandeAchat(['objet' => 'Achat à notifier']);
        $this->activerEmail($this->direction, 'direction@entreprise.mg');
        Event::listen(MessageSending::class, static function (): void {
            throw new \RuntimeException('serveur SMTP indisponible');
        });
        $r = app(EnvoiNotifications039::class)->envoyer();
        self::assertSame([0, 1], [$r['courriels'], $r['echecs']]);
        self::assertSame(0, DB::table('notifications_envoyees_039')->count(), 'rien n’est marqué envoyé après un échec');
        Event::forget(MessageSending::class);
        $r = app(EnvoiNotifications039::class)->envoyer();
        self::assertSame([1, 0], [$r['courriels'], $r['echecs']], 'nouvel essai réussi à l’exécution suivante');
        self::assertSame(1, DB::table('notifications_envoyees_039')->count());
    }

    public function test_un_message_contient_au_plus_vingt_elements(): void
    {
        Mail::fake();
        for ($i = 1; $i <= 25; $i++) {
            $this->demandeAchat(['objet' => 'Achat n° '.$i]);
        }
        $this->activerEmail($this->direction, 'direction@entreprise.mg');
        self::assertSame(20, app(EnvoiNotifications039::class)->envoyer()['elements']);
        self::assertSame(5, app(EnvoiNotifications039::class)->envoyer()['elements']);
        Mail::assertSentCount(2);
    }

    public function test_commande_et_planification(): void
    {
        Mail::fake();
        $this->artisan('fortitude:notifications-envoyer')->expectsOutputToContain('0 e-mail(s) envoyé(s)')->assertSuccessful();
        $commandes = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'fortitude:notifications-envoyer'));
        self::assertCount(1, $commandes);
        self::assertSame('* * * * *', $commandes->first()->expression);
    }
}
```

### FILE: phpunit.fortitude039.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 039 — Notifications">
        <file>tests/Feature/Notifications039FeatureTest.php</file>
    </testsuite></testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
```

### FILE: apply_layout_039.php | MODE: create
```php
<?php
declare(strict_types=1);
// Livraison 039 : place la cloche de notifications dans l'en-tête de l'application. Idempotent, avec sauvegarde dans .fortitude_backups.
$fichier = __DIR__.'/resources/views/layouts/app.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Fichier introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, "notifications039.cloche")) { echo "En-tête déjà à jour.\n"; exit(0); }
$ancres = ["<a class=\"button-link\" href=\"{{ route('compte032.mot-de-passe') }}\">Mon mot de passe</a>", "<form method=\"post\" action=\"{{ route('deconnexion') }}\">"];
$ancre = null;
foreach ($ancres as $candidate) {
    if (substr_count($contenu, $candidate) === 1) { $ancre = $candidate; break; }
}
if ($ancre === null) { fwrite(STDERR, "Ancre de l'en-tête introuvable ou ambiguë : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/layout039_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/app.blade.php');
file_put_contents($fichier, str_replace($ancre, "@include('notifications039.cloche')\n                ".$ancre, $contenu));
echo "En-tête mis à jour. Sauvegarde : $dir\n";
```
