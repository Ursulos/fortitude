# Livraison 025 — Devis commerciaux et conversion en contrat

Installation : voir GUIDE_025_DEVIS_COMMERCIAUX.md.
1. `php apply_patch.php livraison_025_devis_commerciaux.md`
2. `php artisan migrate`
3. `php apply_edits_025.php`
4. `php apply_nav_025.php`

### FILE: database/migrations/2026_11_03_025000_create_devis_commerciaux_025.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Devis commerciaux natifs (cycle de vente : devis → envoi → acceptation → contrat).
 * La table historique `devis` (données V2, lecture seule, statut autoritaire) n'est JAMAIS modifiée.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('devis_commerciaux_025', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedSmallInteger('annee');
            $t->unsignedInteger('sequence');
            $t->string('numero', 30);
            $t->unsignedSmallInteger('revision')->default(1);
            $t->unsignedBigInteger('devis_parent_id')->nullable();
            $t->unsignedBigInteger('opportunite_id')->nullable();
            $t->unsignedBigInteger('prospect_id')->nullable();
            $t->unsignedInteger('client_id')->nullable();
            $t->unsignedInteger('commercial_id')->nullable();
            $t->string('objet', 200);
            $t->enum('statut', ['brouillon', 'envoye', 'accepte', 'refuse', 'annule'])->default('brouillon');
            $t->date('date_devis');
            $t->date('date_validite');
            $t->text('conditions')->nullable();
            $t->decimal('total_ht', 15, 2)->default(0);
            $t->decimal('total_tva', 15, 2)->default(0);
            $t->decimal('total_ttc', 15, 2)->default(0);
            $t->date('date_envoi')->nullable();
            $t->date('date_decision')->nullable();
            $t->string('signataire_client', 150)->nullable();
            $t->string('reference_bon_commande', 60)->nullable();
            $t->string('motif_decision', 200)->nullable();
            $t->unsignedBigInteger('contrat_id')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'numero'], 'uq_025_numero');
            $t->unique(['societe_id', 'annee', 'sequence'], 'uq_025_sequence');
            $t->unique('contrat_id', 'uq_025_contrat');
            $t->index(['societe_id', 'statut', 'date_devis'], 'ix_025_statut');
            $t->index('opportunite_id', 'ix_025_opportunite');
            $t->foreign('societe_id', 'fk_025_societe')->references('id')->on('societes');
            $t->foreign('devis_parent_id', 'fk_025_parent')->references('id')->on('devis_commerciaux_025');
            $t->foreign('opportunite_id', 'fk_025_opportunite')->references('id')->on('opportunites');
            $t->foreign('prospect_id', 'fk_025_prospect')->references('id')->on('prospects');
            $t->foreign('client_id', 'fk_025_client')->references('id')->on('clients');
            $t->foreign('commercial_id', 'fk_025_commercial')->references('id')->on('commerciaux');
            $t->foreign('contrat_id', 'fk_025_contrat')->references('id')->on('contrats_clients');
            $t->foreign('created_by', 'fk_025_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE devis_commerciaux_025 ADD CONSTRAINT chk_025_destinataire CHECK (prospect_id IS NOT NULL OR client_id IS NOT NULL)');
        DB::statement('ALTER TABLE devis_commerciaux_025 ADD CONSTRAINT chk_025_validite CHECK (date_validite >= date_devis)');
        DB::statement('ALTER TABLE devis_commerciaux_025 ADD CONSTRAINT chk_025_totaux CHECK (total_ht >= 0 AND total_tva >= 0 AND total_ttc >= 0)');

        Schema::create('lignes_devis_commerciaux_025', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('devis_id');
            $t->unsignedSmallInteger('ordre');
            $t->unsignedBigInteger('catalogue_reference_id')->nullable();
            $t->string('designation', 200);
            $t->enum('frequence', ['ponctuel', 'mensuel', 'trimestriel', 'annuel'])->default('ponctuel');
            $t->decimal('quantite', 12, 2);
            $t->decimal('prix_unitaire_ht', 15, 2);
            $t->decimal('remise_pourcent', 5, 2)->default(0);
            $t->decimal('tva_taux', 5, 4)->default(0);
            $t->decimal('total_ht', 15, 2);
            $t->decimal('total_tva', 15, 2);
            $t->timestamps();
            $t->index(['devis_id', 'ordre'], 'ix_025_ligne_ordre');
            $t->foreign('societe_id', 'fk_025_ligne_societe')->references('id')->on('societes');
            $t->foreign('devis_id', 'fk_025_ligne_devis')->references('id')->on('devis_commerciaux_025');
            $t->foreign('catalogue_reference_id', 'fk_025_ligne_catalogue')->references('id')->on('catalogue_references_021');
        });
        DB::statement('ALTER TABLE lignes_devis_commerciaux_025 ADD CONSTRAINT chk_025_ligne_quantite CHECK (quantite > 0)');
        DB::statement('ALTER TABLE lignes_devis_commerciaux_025 ADD CONSTRAINT chk_025_ligne_prix CHECK (prix_unitaire_ht >= 0)');
        DB::statement('ALTER TABLE lignes_devis_commerciaux_025 ADD CONSTRAINT chk_025_ligne_remise CHECK (remise_pourcent >= 0 AND remise_pourcent <= 100)');
        DB::statement('ALTER TABLE lignes_devis_commerciaux_025 ADD CONSTRAINT chk_025_ligne_tva CHECK (tva_taux >= 0 AND tva_taux <= 1)');
    }

    public function down(): void
    {
        Schema::dropIfExists('lignes_devis_commerciaux_025');
        Schema::dropIfExists('devis_commerciaux_025');
    }
};
```

### FILE: app/Support/CalculDevis025.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Calculs de devis en décimal exact (jamais de flottant). Arrondi au centime, demi supérieur, ligne par ligne.
 * Les montants sont des chaînes décimales à 2 décimales ; les taux de TVA sont des fractions (0.2000 = 20 %).
 */
final class CalculDevis025
{
    public const FREQUENCES = ['ponctuel', 'mensuel', 'trimestriel', 'annuel'];
    public const PERIODICITES = ['mensuel' => 1, 'trimestriel' => 3, 'semestriel' => 6, 'annuel' => 12];
    private const MOIS_FREQUENCE = ['mensuel' => 1, 'trimestriel' => 3, 'annuel' => 12];

    /** @return array{ht: string, tva: string} */
    public static function ligne(string $quantite, string $prixUnitaireHt, string $remisePourcent, string $tvaTaux): array
    {
        $ht = BigDecimal::of($quantite)->multipliedBy($prixUnitaireHt)
            ->multipliedBy(BigDecimal::of('100')->minus($remisePourcent))->dividedBy('100', 2, RoundingMode::HalfUp);
        $tva = $ht->multipliedBy($tvaTaux)->toScale(2, RoundingMode::HalfUp);
        return ['ht' => (string) $ht, 'tva' => (string) $tva];
    }

    /** @param list<array{ht: string, tva: string}> $lignes @return array{ht: string, tva: string, ttc: string} */
    public static function totaux(array $lignes): array
    {
        $ht = BigDecimal::zero()->toScale(2);
        $tva = BigDecimal::zero()->toScale(2);
        foreach ($lignes as $l) {
            $ht = $ht->plus($l['ht']);
            $tva = $tva->plus($l['tva']);
        }
        return ['ht' => (string) $ht, 'tva' => (string) $tva, 'ttc' => (string) $ht->plus($tva)];
    }

    /** Montant récurrent par période de contrat : chaque ligne récurrente est ramenée à la période choisie. */
    public static function montantParPeriode(array $lignes, string $periodicite): string
    {
        $pas = self::PERIODICITES[$periodicite] ?? throw new \InvalidArgumentException('Périodicité inconnue.');
        $somme = BigDecimal::zero();
        foreach ($lignes as $l) {
            $mois = self::MOIS_FREQUENCE[$l['frequence']] ?? null;
            if ($mois === null) {
                continue;
            }
            $somme = $somme->plus(BigDecimal::of($l['total_ht'])->multipliedBy($pas)->dividedBy($mois, 10, RoundingMode::HalfUp));
        }
        return (string) $somme->toScale(2, RoundingMode::HalfUp);
    }

    /** Total HT des lignes ponctuelles (à facturer une fois, hors contrat). */
    public static function totalPonctuel(array $lignes): string
    {
        $somme = BigDecimal::zero()->toScale(2);
        foreach ($lignes as $l) {
            if ($l['frequence'] === 'ponctuel') {
                $somme = $somme->plus($l['total_ht']);
            }
        }
        return (string) $somme;
    }

    public static function aRecurrent(array $lignes): bool
    {
        foreach ($lignes as $l) {
            if (isset(self::MOIS_FREQUENCE[$l['frequence']])) {
                return true;
            }
        }
        return false;
    }

    /** Périodicité de contrat la plus naturelle : celle de la ligne récurrente la plus fréquente, sinon mensuel. */
    public static function periodiciteSuggeree(array $lignes): string
    {
        $comptes = [];
        foreach ($lignes as $l) {
            if (isset(self::MOIS_FREQUENCE[$l['frequence']])) {
                $comptes[$l['frequence']] = ($comptes[$l['frequence']] ?? 0) + 1;
            }
        }
        if ($comptes === []) {
            return 'mensuel';
        }
        arsort($comptes);
        return array_key_first($comptes);
    }
}
```

### FILE: app/Support/AccesDevis025.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/** Droits des devis : mêmes règles que le module commercial (direction, commercial, accès groupe complet). */
final class AccesDevis025
{
    public static function voir(User $user): bool
    {
        return AccesCommercial::voir($user);
    }

    public static function ecrire(User $user): bool
    {
        return AccesCommercial::ecrire($user);
    }

    /** Vue consolidée du pipeline de toutes les sociétés : accès groupe uniquement. */
    public static function consulterGroupe(?User $user): bool
    {
        return AccesGroupe017::consulter($user);
    }
}
```

### FILE: app/Models/DevisCommercial025.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

/** Devis commercial natif. Isolé par société (scope global). Distinct de la table historique `devis`. */
final class DevisCommercial025 extends Model
{
    use AppartientASociete;

    public const LIBELLES = ['brouillon' => 'Brouillon', 'envoye' => 'Envoyé', 'accepte' => 'Accepté',
        'refuse' => 'Refusé', 'expire' => 'Expiré', 'annule' => 'Annulé'];

    protected $table = 'devis_commerciaux_025';
    protected $fillable = ['annee', 'sequence', 'numero', 'revision', 'devis_parent_id', 'opportunite_id', 'prospect_id',
        'client_id', 'commercial_id', 'objet', 'statut', 'date_devis', 'date_validite', 'conditions',
        'total_ht', 'total_tva', 'total_ttc', 'date_envoi', 'date_decision', 'signataire_client',
        'reference_bon_commande', 'motif_decision', 'contrat_id', 'created_by'];

    /** Statut affiché : un devis envoyé dont la validité est dépassée est expiré (aucune écriture nécessaire). */
    public function statutEffectif(?string $aujourdhui = null): string
    {
        $aujourdhui ??= now()->toDateString();
        if ($this->statut === 'envoye' && (string) $this->date_validite < $aujourdhui) {
            return 'expire';
        }
        return (string) $this->statut;
    }
}
```

### FILE: app/Models/LigneDevisCommercial025.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\AppartientASociete;
use Illuminate\Database\Eloquent\Model;

final class LigneDevisCommercial025 extends Model
{
    use AppartientASociete;

    protected $table = 'lignes_devis_commerciaux_025';
    protected $fillable = ['devis_id', 'ordre', 'catalogue_reference_id', 'designation', 'frequence',
        'quantite', 'prix_unitaire_ht', 'remise_pourcent', 'tva_taux', 'total_ht', 'total_tva'];
}
```

### FILE: app/Services/DevisCommerciaux025.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Actions\GererClient;
use App\Actions\GestionContrats;
use App\Models\Client;
use App\Models\ContratClient;
use App\Models\DevisCommercial025;
use App\Models\LigneDevisCommercial025;
use App\Models\Opportunite;
use App\Models\Prospect;
use App\Models\User;
use App\Support\AccesDevis025;
use App\Support\CalculDevis025;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Cycle de vente d'une société : devis → envoi → acceptation (signature) → contrat.
 * Chaque société travaille sur ses propres devis (scope global) ; les montants sont calculés en décimal exact.
 * La table historique `devis` (V2) n'est jamais lue ni écrite ici.
 */
final class DevisCommerciaux025
{
    public const VALIDITE_JOURS = 30;
    public const STATUTS_AFFICHES = ['brouillon', 'envoye', 'accepte', 'refuse', 'expire', 'annule'];

    // ------------------------------------------------------------------ création / modification

    /** @param array<string, mixed> $d @param list<array<string, mixed>> $lignes @param array<string, mixed> $extras */
    public function creer(User $acteur, array $d, array $lignes, array $extras = []): DevisCommercial025
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $entete = $this->normaliserEntete($d, $societe);
        $calculees = $this->normaliserLignes($lignes, $societe);
        $extras = array_intersect_key($extras, ['devis_parent_id' => 1, 'revision' => 1]);
        for ($essai = 1; ; $essai++) {
            try {
                return DB::transaction(function () use ($acteur, $societe, $entete, $calculees, $extras): DevisCommercial025 {
                    $annee = (int) substr($entete['date_devis'], 0, 4);
                    $sequence = (int) DB::table('devis_commerciaux_025')->where('societe_id', $societe)
                        ->where('annee', $annee)->lockForUpdate()->max('sequence') + 1;
                    $totaux = $this->totauxDe($calculees);
                    $devis = DevisCommercial025::query()->create($entete + $extras + [
                        'annee' => $annee, 'sequence' => $sequence,
                        'numero' => sprintf('DEV-%d-%04d', $annee, $sequence), 'revision' => 1,
                        'total_ht' => $totaux['ht'], 'total_tva' => $totaux['tva'], 'total_ttc' => $totaux['ttc'],
                        'created_by' => $acteur->id,
                    ]);
                    $this->enregistrerLignes((int) $devis->id, $calculees);
                    $devis->refresh();
                    $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'create', null, $devis->getAttributes());
                    return $devis;
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($essai >= 4 || ! str_contains($e->getMessage(), 'uq_025_')) {
                    throw $e; // course sur le numéro : on réessaie avec le numéro suivant.
                }
            }
        }
    }

    /** @param array<string, mixed> $d @param list<array<string, mixed>> $lignes */
    public function modifier(User $acteur, int $id, array $d, array $lignes): DevisCommercial025
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $entete = $this->normaliserEntete($d, $societe);
        $calculees = $this->normaliserLignes($lignes, $societe);
        return DB::transaction(function () use ($societe, $id, $entete, $calculees): DevisCommercial025 {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['brouillon'], 'Seul un devis en brouillon peut être modifié : créez une révision.');
            $avant = $devis->getAttributes();
            $totaux = $this->totauxDe($calculees);
            $devis->fill($entete + ['total_ht' => $totaux['ht'], 'total_tva' => $totaux['tva'], 'total_ttc' => $totaux['ttc']]);
            $devis->save();
            LigneDevisCommercial025::query()->where('devis_id', $devis->id)->delete();
            $this->enregistrerLignes((int) $devis->id, $calculees);
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
            return $devis;
        });
    }

    // ------------------------------------------------------------------ transitions

    public function envoyer(User $acteur, int $id): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($societe, $id): void {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['brouillon'], 'Seul un devis en brouillon peut être envoyé.');
            if (LigneDevisCommercial025::query()->where('devis_id', $devis->id)->count() === 0) {
                throw ValidationException::withMessages(['devis' => 'Ajoutez au moins une ligne avant d’envoyer le devis.']);
            }
            if (BigDecimal::of((string) $devis->total_ht)->isLessThanOrEqualTo(0)) {
                throw ValidationException::withMessages(['devis' => 'Le total hors taxe doit être strictement positif.']);
            }
            $aujourdhui = now()->toDateString();
            if ((string) $devis->date_validite < $aujourdhui) {
                throw ValidationException::withMessages(['devis' => 'La date de validité est dépassée : créez une révision.']);
            }
            $avant = $devis->getAttributes();
            $devis->statut = 'envoye';
            $devis->date_envoi = $aujourdhui;
            $devis->save();
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
            $this->avancerOpportunite($societe, $devis->opportunite_id, 'proposition', false);
        });
    }

    /** @param array{date_decision?: string, signataire_client?: string, reference_bon_commande?: ?string} $d */
    public function accepter(User $acteur, int $id, array $d): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $date = $this->dateValide((string) ($d['date_decision'] ?? now()->toDateString()), 'date_decision');
        $signataire = trim((string) ($d['signataire_client'] ?? ''));
        if (mb_strlen($signataire) < 2 || mb_strlen($signataire) > 150) {
            throw ValidationException::withMessages(['signataire_client' => 'Nom du signataire côté client obligatoire (2 à 150 caractères).']);
        }
        $bon = trim((string) ($d['reference_bon_commande'] ?? ''));
        if (mb_strlen($bon) > 60) {
            throw ValidationException::withMessages(['reference_bon_commande' => '60 caractères maximum.']);
        }
        DB::transaction(function () use ($societe, $id, $date, $signataire, $bon): void {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['envoye'], 'Seul un devis envoyé peut être accepté.');
            if ($date > now()->toDateString()) {
                throw ValidationException::withMessages(['date_decision' => 'La date d’acceptation ne peut pas être dans le futur.']);
            }
            if ($date < (string) $devis->date_envoi) {
                throw ValidationException::withMessages(['date_decision' => 'L’acceptation ne peut pas précéder l’envoi du devis.']);
            }
            if ($date > (string) $devis->date_validite) {
                throw ValidationException::withMessages(['date_decision' => 'Le devis n’était plus valide à cette date : créez une révision.']);
            }
            $avant = $devis->getAttributes();
            $devis->fill(['statut' => 'accepte', 'date_decision' => $date, 'signataire_client' => $signataire,
                'reference_bon_commande' => $bon === '' ? null : $bon]);
            $devis->save();
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
            $this->avancerOpportunite($societe, $devis->opportunite_id, 'gagne', true, (string) $devis->total_ht);
        });
    }

    public function refuser(User $acteur, int $id, string $motif, bool $opportunitePerdue = false): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = $this->motif($motif);
        DB::transaction(function () use ($societe, $id, $motif, $opportunitePerdue): void {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['envoye'], 'Seul un devis envoyé peut être refusé.');
            $avant = $devis->getAttributes();
            $devis->fill(['statut' => 'refuse', 'date_decision' => now()->toDateString(), 'motif_decision' => $motif]);
            $devis->save();
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
            if ($opportunitePerdue) {
                $this->avancerOpportunite($societe, $devis->opportunite_id, 'perdu', true);
            }
        });
    }

    public function annuler(User $acteur, int $id, string $motif): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = $this->motif($motif);
        DB::transaction(function () use ($societe, $id, $motif): void {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['brouillon', 'envoye'], 'Un devis accepté ou déjà clôturé ne peut pas être annulé.');
            $avant = $devis->getAttributes();
            $devis->fill(['statut' => 'annule', 'date_decision' => now()->toDateString(), 'motif_decision' => $motif]);
            $devis->save();
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
        });
    }

    /** Nouvelle révision en brouillon (négociation) : mêmes lignes, nouveau numéro, lien vers le devis d'origine. */
    public function dupliquer(User $acteur, int $id): DevisCommercial025
    {
        $this->exiger($acteur);
        $source = DevisCommercial025::query()->findOrFail($id);
        $lignes = array_map(static fn (array $l): array => [
            'catalogue_reference_id' => $l['catalogue_reference_id'], 'designation' => $l['designation'],
            'frequence' => $l['frequence'], 'quantite' => $l['quantite'], 'prix_unitaire_ht' => $l['prix_unitaire_ht'],
            'remise_pourcent' => $l['remise_pourcent'], 'tva_taux' => $l['tva_taux'],
        ], $this->lignes((int) $source->id));
        $copie = $this->creer($acteur, [
            'opportunite_id' => $source->opportunite_id, 'prospect_id' => $source->prospect_id, 'client_id' => $source->client_id,
            'commercial_id' => $source->commercial_id, 'objet' => $source->objet, 'conditions' => $source->conditions,
            'date_devis' => now()->toDateString(), 'date_validite' => now()->addDays(self::VALIDITE_JOURS)->toDateString(),
        ], $lignes, ['devis_parent_id' => $source->id, 'revision' => (int) $source->revision + 1]);
        return $copie;
    }

    // ------------------------------------------------------------------ conversion en contrat

    /**
     * @param array{periodicite?: string, date_debut?: string, date_fin?: ?string, reference?: string,
     *              client_id?: ?int, creer_client?: bool, client_code?: string, client_nom?: ?string} $o
     */
    public function convertir(User $acteur, int $id, array $o): ContratClient
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        // La conversion crée un contrat (et éventuellement un client) : droits du module contrats requis,
        // y compris pour un collaborateur d'une société prestataire dont le profil est en lecture seule sur les contrats.
        abort_unless(ModulesSocietes022::autoriseDansSociete($acteur, $societe, 'contrats', true), 403);

        return DB::transaction(function () use ($acteur, $societe, $id, $o): ContratClient {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['accepte'], 'Seul un devis accepté peut être converti en contrat.');
            if ($devis->contrat_id !== null) {
                throw ValidationException::withMessages(['devis' => 'Ce devis est déjà converti en contrat.']);
            }
            $lignes = $this->lignes((int) $devis->id);
            if (! CalculDevis025::aRecurrent($lignes)) {
                throw ValidationException::withMessages(['devis' => 'Ce devis ne contient aucune ligne récurrente : il n’y a pas de contrat à créer (facturez les lignes ponctuelles).']);
            }
            $periodicite = (string) ($o['periodicite'] ?? CalculDevis025::periodiciteSuggeree($lignes));
            if (! array_key_exists($periodicite, CalculDevis025::PERIODICITES)) {
                throw ValidationException::withMessages(['periodicite' => 'Périodicité inconnue.']);
            }
            $montant = CalculDevis025::montantParPeriode($lignes, $periodicite);
            if (BigDecimal::of($montant)->isLessThanOrEqualTo(0)) {
                throw ValidationException::withMessages(['devis' => 'Le montant récurrent calculé est nul : aucun contrat possible.']);
            }
            $debut = $this->dateValide((string) ($o['date_debut'] ?? now()->toDateString()), 'date_debut');
            $fin = ($o['date_fin'] ?? null) === null || $o['date_fin'] === '' ? null : $this->dateValide((string) $o['date_fin'], 'date_fin');
            if ($fin !== null && $fin < $debut) {
                throw ValidationException::withMessages(['date_fin' => 'La fin ne peut pas précéder le début.']);
            }
            $reference = trim((string) ($o['reference'] ?? ''));
            $reference = $reference !== '' ? $reference : 'CTR-'.substr((string) $devis->numero, 4);
            if (mb_strlen($reference) > 60 || ContratClient::query()->where('reference', $reference)->exists()) {
                throw ValidationException::withMessages(['reference' => 'Référence de contrat vide, trop longue ou déjà utilisée.']);
            }

            $clientId = $devis->client_id !== null ? (int) $devis->client_id : null;
            if ($clientId === null && ($o['client_id'] ?? null) !== null && $o['client_id'] !== '') {
                $clientId = Client::query()->whereKey((int) $o['client_id'])->value('id');
                if ($clientId === null) {
                    throw ValidationException::withMessages(['client_id' => 'Client introuvable.']);
                }
                $clientId = (int) $clientId;
            }
            if ($clientId === null) {
                $clientId = $this->creerClientDepuisProspect($acteur, $societe, $devis, $o);
            }

            $ponctuel = CalculDevis025::totalPonctuel($lignes);
            $notes = sprintf('Issu du devis %s (révision %d), accepté le %s par %s.', $devis->numero, $devis->revision,
                $devis->date_decision, $devis->signataire_client);
            if (BigDecimal::of($ponctuel)->isGreaterThan(0)) {
                $notes .= ' Lignes ponctuelles à facturer hors contrat : '.$ponctuel.' HT.';
            }
            $contrat = app(GestionContrats::class)->creer([
                'client_id' => $clientId, 'opportunite_id' => $devis->opportunite_id, 'reference' => $reference,
                'objet' => mb_substr((string) $devis->objet, 0, 200), 'date_debut' => $debut, 'date_fin' => $fin,
                'periodicite' => $periodicite, 'montant_ht_previsionnel' => $montant, 'notes' => $notes,
            ]);
            $avant = $devis->getAttributes();
            $devis->fill(['contrat_id' => $contrat->id, 'client_id' => $clientId])->save();
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
            $this->avancerOpportunite($societe, $devis->opportunite_id, 'gagne', true, (string) $devis->total_ht);
            return $contrat;
        });
    }

    // ------------------------------------------------------------------ lecture

    /** @return list<array<string, mixed>> */
    public function lignes(int $devisId): array
    {
        return LigneDevisCommercial025::query()->where('devis_id', $devisId)->orderBy('ordre')->get()
            ->map(static fn (LigneDevisCommercial025 $l): array => $l->getAttributes())->all();
    }

    /** @param array{statut?: ?string, annee?: ?int, opportunite_id?: ?int, q?: ?string} $f */
    public function requete(array $f): Builder
    {
        $q = DevisCommercial025::query()
            ->leftJoin('clients as c', static fn ($j) => $j->on('c.id', '=', 'devis_commerciaux_025.client_id')->on('c.societe_id', '=', 'devis_commerciaux_025.societe_id'))
            ->leftJoin('prospects as p', static fn ($j) => $j->on('p.id', '=', 'devis_commerciaux_025.prospect_id')->on('p.societe_id', '=', 'devis_commerciaux_025.societe_id'))
            ->select('devis_commerciaux_025.*', 'c.nom as client_nom', 'p.nom as prospect_nom');
        $aujourdhui = now()->toDateString();
        $statut = $f['statut'] ?? null;
        if ($statut === 'expire') {
            $q->where('devis_commerciaux_025.statut', 'envoye')->where('devis_commerciaux_025.date_validite', '<', $aujourdhui);
        } elseif ($statut === 'envoye') {
            $q->where('devis_commerciaux_025.statut', 'envoye')->where('devis_commerciaux_025.date_validite', '>=', $aujourdhui);
        } elseif ($statut !== null && $statut !== '') {
            $q->where('devis_commerciaux_025.statut', $statut);
        }
        if (! empty($f['annee'])) {
            $q->where('devis_commerciaux_025.annee', (int) $f['annee']);
        }
        if (! empty($f['opportunite_id'])) {
            $q->where('devis_commerciaux_025.opportunite_id', (int) $f['opportunite_id']);
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where('devis_commerciaux_025.numero', 'like', $terme)
                ->orWhere('devis_commerciaux_025.objet', 'like', $terme));
        }
        return $q->orderByDesc('devis_commerciaux_025.id');
    }

    /** Tableau de bord commercial de la société active pour une année. */
    public function synthese(int $annee): array
    {
        $societe = SocieteActive::id(Auth::user());
        return $this->agreger($annee, $societe)[$societe] ?? $this->ligneVide();
    }

    /** Pipeline consolidé (accès groupe) : une ligne par société et un total. Les devis sont tous externes (pas d'intragroupe). */
    public function syntheseGroupe(int $annee): array
    {
        $parSociete = $this->agreger($annee, null);
        $lignes = [];
        $total = $this->ligneVide();
        foreach (DB::table('societes')->orderBy('nom')->get(['id', 'code', 'nom', 'actif']) as $s) {
            $l = $parSociete[(int) $s->id] ?? $this->ligneVide();
            if (! $s->actif && $l['nombre'] === 0) {
                continue;
            }
            $lignes[] = ['id' => (int) $s->id, 'code' => $s->code, 'nom' => $s->nom] + $l;
            foreach (['nombre', 'envoyes', 'acceptes', 'refuses', 'expires', 'en_cours'] as $k) {
                $total[$k] += $l[$k];
            }
            foreach (['montant_en_cours', 'montant_signe', 'recurrent_mensuel_signe'] as $k) {
                $total[$k] = (string) BigDecimal::of($total[$k])->plus($l[$k])->toScale(2);
            }
        }
        $total['taux'] = $this->taux($total['acceptes'], $total['refuses'], $total['expires']);
        return ['lignes' => $lignes, 'total' => $total];
    }

    // ------------------------------------------------------------------ interne

    private function ligneVide(): array
    {
        return ['nombre' => 0, 'envoyes' => 0, 'acceptes' => 0, 'refuses' => 0, 'expires' => 0, 'en_cours' => 0,
            'montant_en_cours' => '0.00', 'montant_signe' => '0.00', 'recurrent_mensuel_signe' => '0.00',
            'delai_moyen_jours' => null, 'a_relancer' => 0, 'taux' => null];
    }

    private function taux(int $acceptes, int $refuses, int $expires): ?string
    {
        $decides = $acceptes + $refuses + $expires;
        return $decides === 0 ? null : (string) BigDecimal::of($acceptes * 100)->dividedBy($decides, 1, \Brick\Math\RoundingMode::HalfUp);
    }

    /** @return array<int, array<string, mixed>> indexé par société (société active si $societe est renseignée) */
    private function agreger(int $annee, ?int $societe): array
    {
        $du = sprintf('%04d-01-01', $annee);
        $au = sprintf('%04d-12-31', $annee);
        $aujourdhui = now()->toDateString();
        $base = static function (string $alias = 'd') use ($societe, $du, $au) {
            $q = DB::table('devis_commerciaux_025 as '.$alias)->whereBetween($alias.'.date_devis', [$du, $au]);
            return $societe === null ? $q : $q->where($alias.'.societe_id', $societe);
        };
        $sorties = [];
        $lignes = $base()->selectRaw(
            "d.societe_id, CASE WHEN d.statut = 'envoye' AND d.date_validite < ? THEN 'expire' ELSE d.statut END AS st, "
            .'COUNT(*) AS n, SUM(d.total_ht) AS ht, '
            ."SUM(CASE WHEN d.statut = 'envoye' AND d.date_validite >= ? AND d.date_validite <= ? THEN 1 ELSE 0 END) AS relance, "
            ."AVG(CASE WHEN d.statut = 'accepte' THEN DATEDIFF(d.date_decision, d.date_envoi) END) AS delai",
            [$aujourdhui, $aujourdhui, now()->addDays(7)->toDateString()]
        )->groupBy('d.societe_id', 'st')->get();
        foreach ($lignes as $r) {
            $id = (int) $r->societe_id;
            $sorties[$id] ??= $this->ligneVide();
            $n = (int) $r->n;
            $ht = (string) BigDecimal::of((string) $r->ht)->toScale(2);
            if ($r->st !== 'annule' && $r->st !== 'brouillon') {
                $sorties[$id]['envoyes'] += $n;
            }
            $sorties[$id]['nombre'] += $n;
            $sorties[$id]['a_relancer'] += (int) $r->relance;
            match ($r->st) {
                'accepte' => [$sorties[$id]['acceptes'] += $n, $sorties[$id]['montant_signe'] = (string) BigDecimal::of($sorties[$id]['montant_signe'])->plus($ht)->toScale(2),
                    $sorties[$id]['delai_moyen_jours'] = $r->delai === null ? null : (string) BigDecimal::of((string) $r->delai)->toScale(1, \Brick\Math\RoundingMode::HalfUp)],
                'refuse' => $sorties[$id]['refuses'] += $n,
                'expire' => $sorties[$id]['expires'] += $n,
                'envoye' => [$sorties[$id]['en_cours'] += $n, $sorties[$id]['montant_en_cours'] = (string) BigDecimal::of($sorties[$id]['montant_en_cours'])->plus($ht)->toScale(2)],
                default => null,
            };
        }
        $recurrents = $base()->join('lignes_devis_commerciaux_025 as l', 'l.devis_id', '=', 'd.id')
            ->where('d.statut', 'accepte')
            ->selectRaw("d.societe_id, SUM(CASE l.frequence WHEN 'mensuel' THEN l.total_ht WHEN 'trimestriel' THEN l.total_ht / 3 WHEN 'annuel' THEN l.total_ht / 12 ELSE 0 END) AS mensuel")
            ->groupBy('d.societe_id')->get();
        foreach ($recurrents as $r) {
            $id = (int) $r->societe_id;
            $sorties[$id] ??= $this->ligneVide();
            $sorties[$id]['recurrent_mensuel_signe'] = (string) BigDecimal::of((string) $r->mensuel)->toScale(2, \Brick\Math\RoundingMode::HalfUp);
        }
        foreach ($sorties as $id => $l) {
            $sorties[$id]['taux'] = $this->taux($l['acceptes'], $l['refuses'], $l['expires']);
        }
        return $sorties;
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesDevis025::ecrire($acteur), 403);
        abort_unless((int) Auth::id() === (int) $acteur->id, 403);
    }

    private function verrouiller(int $id): DevisCommercial025
    {
        return DevisCommercial025::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /** @param list<string> $permis */
    private function exigerStatut(DevisCommercial025 $devis, array $permis, string $message): void
    {
        if (! in_array((string) $devis->statut, $permis, true)) {
            throw ValidationException::withMessages(['devis' => $message]);
        }
    }

    private function motif(string $motif): string
    {
        $motif = trim($motif);
        if (mb_strlen($motif) < 5 || mb_strlen($motif) > 200) {
            throw ValidationException::withMessages(['motif' => 'Motif obligatoire (5 à 200 caractères).']);
        }
        return $motif;
    }

    private function dateValide(string $date, string $champ): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([$champ => 'Date invalide (AAAA-MM-JJ).']);
        }
        return $date;
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliserEntete(array $d, int $societe): array
    {
        $objet = trim((string) ($d['objet'] ?? ''));
        if ($objet === '' || mb_strlen($objet) > 200) {
            throw ValidationException::withMessages(['objet' => 'Objet obligatoire (200 caractères maximum).']);
        }
        $dateDevis = $this->dateValide((string) ($d['date_devis'] ?? ''), 'date_devis');
        $validite = $this->dateValide((string) ($d['date_validite'] ?? ''), 'date_validite');
        if ($validite < $dateDevis) {
            throw ValidationException::withMessages(['date_validite' => 'La validité ne peut pas précéder la date du devis.']);
        }
        $conditions = isset($d['conditions']) ? trim((string) $d['conditions']) : null;
        if ($conditions !== null && mb_strlen($conditions) > 5000) {
            throw ValidationException::withMessages(['conditions' => '5000 caractères maximum.']);
        }
        $opportuniteId = $this->entier($d['opportunite_id'] ?? null);
        $prospectId = $this->entier($d['prospect_id'] ?? null);
        $clientId = $this->entier($d['client_id'] ?? null);
        if ($opportuniteId !== null) {
            $opportunite = Opportunite::query()->find($opportuniteId);
            if ($opportunite === null) {
                throw ValidationException::withMessages(['opportunite_id' => 'Opportunité introuvable.']);
            }
            $prospectId = (int) $opportunite->prospect_id;
        }
        if ($prospectId !== null) {
            $prospect = Prospect::query()->find($prospectId);
            if ($prospect === null) {
                throw ValidationException::withMessages(['prospect_id' => 'Prospect introuvable.']);
            }
            $clientId ??= $prospect->client_id === null ? null : (int) $prospect->client_id;
        }
        if ($clientId !== null && ! Client::query()->whereKey($clientId)->exists()) {
            throw ValidationException::withMessages(['client_id' => 'Client introuvable.']);
        }
        if ($prospectId === null && $clientId === null) {
            throw ValidationException::withMessages(['client_id' => 'Choisissez une opportunité, un prospect ou un client.']);
        }
        $commercialId = $this->entier($d['commercial_id'] ?? null);
        if ($commercialId !== null && ! DB::table('commerciaux')->where('societe_id', $societe)->where('id', $commercialId)->where('actif', 1)->exists()) {
            throw ValidationException::withMessages(['commercial_id' => 'Commercial introuvable ou inactif.']);
        }
        return ['opportunite_id' => $opportuniteId, 'prospect_id' => $prospectId, 'client_id' => $clientId,
            'commercial_id' => $commercialId, 'objet' => $objet, 'date_devis' => $dateDevis, 'date_validite' => $validite,
            'conditions' => $conditions === '' ? null : $conditions];
    }

    private function entier(mixed $v): ?int
    {
        return $v === null || $v === '' ? null : (int) $v;
    }

    /**
     * @param list<array<string, mixed>> $lignes
     * @return list<array<string, mixed>>
     */
    private function normaliserLignes(array $lignes, int $societe): array
    {
        if ($lignes === [] || count($lignes) > 50) {
            throw ValidationException::withMessages(['lignes' => 'Entre 1 et 50 lignes sont requises.']);
        }
        $sorties = [];
        $i = 0;
        foreach (array_values($lignes) as $l) {
            $cle = 'lignes.'.$i;
            $designation = trim((string) ($l['designation'] ?? ''));
            if ($designation === '' || mb_strlen($designation) > 200) {
                throw ValidationException::withMessages([$cle.'.designation' => 'Désignation obligatoire (200 caractères maximum).']);
            }
            $frequence = (string) ($l['frequence'] ?? 'ponctuel');
            if (! in_array($frequence, CalculDevis025::FREQUENCES, true)) {
                throw ValidationException::withMessages([$cle.'.frequence' => 'Fréquence inconnue.']);
            }
            try {
                $quantite = BigDecimal::of((string) ($l['quantite'] ?? ''))->toScale(2);
                $prix = BigDecimal::of((string) ($l['prix_unitaire_ht'] ?? ''))->toScale(2);
                $remise = BigDecimal::of((string) ($l['remise_pourcent'] ?? '0'))->toScale(2);
                $tva = BigDecimal::of((string) ($l['tva_taux'] ?? '0'))->toScale(4);
            } catch (MathException) {
                throw ValidationException::withMessages([$cle.'.quantite' => 'Montants invalides (2 décimales maximum, TVA à 4).']);
            }
            if ($quantite->isLessThanOrEqualTo(0) || $quantite->isGreaterThan('9999999999.99')) {
                throw ValidationException::withMessages([$cle.'.quantite' => 'La quantité doit être strictement positive.']);
            }
            if ($prix->isLessThan(0) || $prix->isGreaterThan('9999999999999.99')) {
                throw ValidationException::withMessages([$cle.'.prix_unitaire_ht' => 'Le prix unitaire doit être positif.']);
            }
            if ($remise->isLessThan(0) || $remise->isGreaterThan(100)) {
                throw ValidationException::withMessages([$cle.'.remise_pourcent' => 'La remise doit être comprise entre 0 et 100 %.']);
            }
            if ($tva->isLessThan(0) || $tva->isGreaterThan(1)) {
                throw ValidationException::withMessages([$cle.'.tva_pourcent' => 'La TVA doit être comprise entre 0 et 100 %.']);
            }
            $reference = $this->entier($l['catalogue_reference_id'] ?? null);
            if ($reference !== null && ! DB::table('catalogue_references_021')->where('societe_id', $societe)->where('id', $reference)->exists()) {
                throw ValidationException::withMessages([$cle.'.catalogue_reference_id' => 'Référence du catalogue introuvable.']);
            }
            $calcul = CalculDevis025::ligne((string) $quantite, (string) $prix, (string) $remise, (string) $tva);
            $sorties[] = ['ordre' => ++$i, 'catalogue_reference_id' => $reference, 'designation' => $designation,
                'frequence' => $frequence, 'quantite' => (string) $quantite, 'prix_unitaire_ht' => (string) $prix,
                'remise_pourcent' => (string) $remise, 'tva_taux' => (string) $tva,
                'total_ht' => $calcul['ht'], 'total_tva' => $calcul['tva']];
        }
        return $sorties;
    }

    /** @param list<array<string, mixed>> $calculees @return array{ht: string, tva: string, ttc: string} */
    private function totauxDe(array $calculees): array
    {
        return CalculDevis025::totaux(array_map(static fn (array $l): array => ['ht' => $l['total_ht'], 'tva' => $l['total_tva']], $calculees));
    }

    /** @param list<array<string, mixed>> $calculees */
    private function enregistrerLignes(int $devisId, array $calculees): void
    {
        foreach ($calculees as $l) {
            LigneDevisCommercial025::query()->create($l + ['devis_id' => $devisId]);
        }
    }

    private function creerClientDepuisProspect(User $acteur, int $societe, DevisCommercial025 $devis, array $o): int
    {
        if (! (bool) ($o['creer_client'] ?? false)) {
            throw ValidationException::withMessages(['client_id' => 'Choisissez un client existant ou demandez la création du client.']);
        }
        // Règle de la matrice de droits existante : seule la direction crée un client.
        abort_unless(Gate::forUser($acteur)->allows('create', Client::class)
            && ModulesSocietes022::autoriseDansSociete($acteur, $societe, 'clients', true), 403);
        $prospect = $devis->prospect_id === null ? null : Prospect::query()->find((int) $devis->prospect_id);
        if ($prospect === null) {
            throw ValidationException::withMessages(['client_id' => 'Aucun prospect à transformer en client.']);
        }
        $code = trim((string) ($o['client_code'] ?? ''));
        if ($code === '' || mb_strlen($code) > 20 || Client::query()->where('code', $code)->exists()) {
            throw ValidationException::withMessages(['client_code' => 'Code client obligatoire (20 caractères maximum) et unique.']);
        }
        $nom = trim((string) ($o['client_nom'] ?? '')) !== '' ? trim((string) $o['client_nom']) : (string) $prospect->nom;
        $client = app(GererClient::class)->creer([
            'code' => $code, 'nom' => mb_substr($nom, 0, 200), 'telephone' => $prospect->telephone, 'email' => $prospect->email,
            'observations' => 'Créé depuis le devis '.$devis->numero.'.', 'actif' => true,
        ]);
        if ($prospect->client_id === null) {
            $avant = $prospect->getAttributes();
            $prospect->client_id = $client->id;
            $prospect->save();
            $this->auditer($societe, 'prospects', (int) $prospect->id, 'update', $avant, $prospect->getAttributes());
        }
        return (int) $client->id;
    }

    /** Fait progresser l'opportunité liée (jamais en arrière, sauf perte explicite) et la journalise. */
    private function avancerOpportunite(int $societe, mixed $opportuniteId, string $etape, bool $force, ?string $montant = null): void
    {
        if ($opportuniteId === null) {
            return;
        }
        $o = Opportunite::query()->whereKey((int) $opportuniteId)->lockForUpdate()->first();
        if ($o === null || $o->etape === $etape) {
            return;
        }
        $ordre = ['qualification' => 1, 'proposition' => 2, 'negociation' => 3, 'gagne' => 4, 'perdu' => 4];
        if (! $force && ($ordre[$o->etape] ?? 0) >= ($ordre[$etape] ?? 0)) {
            return;
        }
        if ($o->etape === 'gagne' && $etape === 'perdu') {
            return; // une affaire gagnée ne devient jamais perdue automatiquement.
        }
        $avant = $o->getAttributes();
        $o->etape = $etape;
        if ($etape === 'gagne') {
            $o->probabilite = 100;
            if ($montant !== null) {
                $o->montant_estime_ht = $montant;
            }
        } elseif ($etape === 'perdu') {
            $o->probabilite = 0;
        }
        $o->save();
        $this->auditer($societe, 'opportunites', (int) $o->id, 'update', $avant, $o->getAttributes());
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, string $table, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => $table, 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
```

### FILE: app/Http/Requests/EnregistrerDevis025Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesDevis025;
use App\Support\CalculDevis025;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class EnregistrerDevis025Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesDevis025::ecrire($this->user());
    }

    /** Les lignes entièrement vides (formulaire à lignes fixes) sont ignorées. */
    protected function prepareForValidation(): void
    {
        $lignes = [];
        foreach ((array) $this->input('lignes', []) as $l) {
            if (! is_array($l)) {
                continue;
            }
            if (trim((string) ($l['designation'] ?? '')) === '' && trim((string) ($l['prix_unitaire_ht'] ?? '')) === '') {
                continue;
            }
            $l['quantite'] = trim((string) ($l['quantite'] ?? '')) === '' ? '1' : trim((string) $l['quantite']);
            $l['frequence'] = trim((string) ($l['frequence'] ?? '')) === '' ? 'ponctuel' : $l['frequence'];
            foreach (['remise_pourcent', 'tva_pourcent'] as $k) {
                $l[$k] = trim((string) ($l[$k] ?? '')) === '' ? '0' : trim((string) $l[$k]);
            }
            $lignes[] = $l;
        }
        $this->merge(['lignes' => $lignes]);
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'objet' => ['required', 'string', 'max:200'],
            'opportunite_id' => ['nullable', 'integer', Rule::exists('opportunites', 'id')->where('societe_id', $societe)],
            'prospect_id' => ['nullable', 'integer', Rule::exists('prospects', 'id')->where('societe_id', $societe)],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'commercial_id' => ['nullable', 'integer', Rule::exists('commerciaux', 'id')->where('societe_id', $societe)->where('actif', 1)],
            'date_devis' => ['required', 'date_format:Y-m-d'],
            'date_validite' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_devis'],
            'conditions' => ['nullable', 'string', 'max:5000'],
            'lignes' => ['required', 'array', 'min:1', 'max:50'],
            'lignes.*.designation' => ['required', 'string', 'max:200'],
            'lignes.*.catalogue_reference_id' => ['nullable', 'integer', Rule::exists('catalogue_references_021', 'id')->where('societe_id', $societe)],
            'lignes.*.frequence' => ['required', Rule::in(CalculDevis025::FREQUENCES)],
            'lignes.*.quantite' => ['required', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'lignes.*.prix_unitaire_ht' => ['required', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'lignes.*.remise_pourcent' => ['required', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'lignes.*.tva_pourcent' => ['required', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'lignes.required' => 'Ajoutez au moins une ligne au devis.',
            'lignes.min' => 'Ajoutez au moins une ligne au devis.',
            'lignes.*.designation.required' => 'Chaque ligne doit avoir une désignation.',
            'lignes.*.quantite.regex' => 'Quantité invalide : nombre positif avec un point décimal, 2 décimales maximum.',
            'lignes.*.prix_unitaire_ht.regex' => 'Prix unitaire invalide : nombre positif avec un point décimal, 2 décimales maximum.',
            'lignes.*.remise_pourcent.regex' => 'Remise invalide (pourcentage, 2 décimales maximum).',
            'lignes.*.tva_pourcent.regex' => 'TVA invalide (pourcentage, 2 décimales maximum).',
            'date_validite.after_or_equal' => 'La validité ne peut pas précéder la date du devis.',
        ];
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} entête et lignes prêtes pour le service */
    public function donnees(): array
    {
        $v = $this->validated();
        $lignes = [];
        foreach ($v['lignes'] as $l) {
            $l['tva_taux'] = (string) BigDecimal::of($l['tva_pourcent'])->dividedBy('100', 4, RoundingMode::HalfUp);
            unset($l['tva_pourcent']);
            $lignes[] = $l;
        }
        unset($v['lignes']);
        return [$v, $lignes];
    }
}
```

### FILE: app/Http/Requests/AccepterDevis025Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesDevis025;
use Illuminate\Foundation\Http\FormRequest;

final class AccepterDevis025Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesDevis025::ecrire($this->user());
    }

    public function rules(): array
    {
        return [
            'date_decision' => ['required', 'date_format:Y-m-d'],
            'signataire_client' => ['required', 'string', 'min:2', 'max:150'],
            'reference_bon_commande' => ['nullable', 'string', 'max:60'],
        ];
    }
}
```

### FILE: app/Http/Requests/RefuserDevis025Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesDevis025;
use Illuminate\Foundation\Http\FormRequest;

final class RefuserDevis025Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesDevis025::ecrire($this->user());
    }

    public function rules(): array
    {
        return ['motif' => ['required', 'string', 'min:5', 'max:200'], 'opportunite_perdue' => ['nullable', 'boolean']];
    }
}
```

### FILE: app/Http/Requests/AnnulerDevis025Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesDevis025;
use Illuminate\Foundation\Http\FormRequest;

final class AnnulerDevis025Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesDevis025::ecrire($this->user());
    }

    public function rules(): array
    {
        return ['motif' => ['required', 'string', 'min:5', 'max:200']];
    }
}
```

### FILE: app/Http/Requests/ConvertirDevis025Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesDevis025;
use App\Support\CalculDevis025;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ConvertirDevis025Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesDevis025::ecrire($this->user());
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'periodicite' => ['nullable', Rule::in(array_keys(CalculDevis025::PERIODICITES))],
            'date_debut' => ['required', 'date_format:Y-m-d'],
            'date_fin' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_debut'],
            'reference' => ['nullable', 'string', 'max:60'],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'creer_client' => ['nullable', 'boolean'],
            'client_code' => ['nullable', 'string', 'max:20'],
            'client_nom' => ['nullable', 'string', 'max:200'],
        ];
    }
}
```

### FILE: app/Http/Controllers/DevisCommerciaux025Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AccepterDevis025Request;
use App\Http\Requests\AnnulerDevis025Request;
use App\Http\Requests\ConvertirDevis025Request;
use App\Http\Requests\EnregistrerDevis025Request;
use App\Http\Requests\RefuserDevis025Request;
use App\Models\Client;
use App\Models\ContratClient;
use App\Models\DevisCommercial025;
use App\Models\Opportunite;
use App\Models\Prospect;
use App\Services\DevisCommerciaux025;
use App\Support\AccesDevis025;
use App\Support\CalculDevis025;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class DevisCommerciaux025Controller extends Controller
{
    public function index(Request $request, DevisCommerciaux025 $service): View
    {
        abort_unless(AccesDevis025::voir($request->user()), 403);
        $f = $request->validate([
            'statut' => ['nullable', Rule::in(DevisCommerciaux025::STATUTS_AFFICHES)],
            'annee' => ['nullable', 'integer', 'between:2000,2100'],
            'opportunite_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:60'],
        ]);
        $annee = (int) ($f['annee'] ?? date('Y'));
        // « annee » absent = année en cours ; « annee » vide = toutes les années pour la liste.
        $anneeListe = $request->has('annee') ? ($f['annee'] ?? null) : $annee;
        return view('devis025.index', [
            'devis' => $service->requete(['annee' => $anneeListe] + $f)->paginate(25)->withQueryString(),
            'synthese' => $service->synthese($annee),
            'annee' => $annee, 'filtres' => $f,
            'statuts' => DevisCommerciaux025::STATUTS_AFFICHES,
            'peutEcrire' => AccesDevis025::ecrire($request->user()),
        ]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesDevis025::ecrire($request->user()), 403);
        $prefill = ['objet' => '', 'opportunite_id' => null, 'date_devis' => now()->toDateString(),
            'date_validite' => now()->addDays(DevisCommerciaux025::VALIDITE_JOURS)->toDateString(),
            'conditions' => "Paiement : à définir.\nDélai de réalisation : à définir.", 'lignes' => []];
        $opportunite = $request->integer('opportunite');
        if ($opportunite > 0 && ($o = Opportunite::query()->find($opportunite)) !== null) {
            $prefill['objet'] = (string) $o->titre;
            $prefill['opportunite_id'] = (int) $o->id;
        }
        return view('devis025.formulaire', $this->donneesFormulaire($request) + ['devis' => null, 'valeurs' => $prefill]);
    }

    public function store(EnregistrerDevis025Request $request, DevisCommerciaux025 $service): RedirectResponse
    {
        [$entete, $lignes] = $request->donnees();
        $devis = $service->creer($request->user(), $entete, $lignes);
        return redirect()->route('commercial.devis.show', $devis->id)->with('succes', 'Devis '.$devis->numero.' enregistré en brouillon.');
    }

    public function show(Request $request, int $devis, DevisCommerciaux025 $service): View
    {
        abort_unless(AccesDevis025::voir($request->user()), 403);
        $d = $service->requete([])->where('devis_commerciaux_025.id', $devis)->firstOrFail();
        $lignes = $service->lignes($devis);
        $peutEcrire = AccesDevis025::ecrire($request->user());
        $recurrent = CalculDevis025::aRecurrent($lignes);
        $societe = SocieteActive::id($request->user());
        $apercu = [];
        if ($recurrent) {
            foreach (array_keys(CalculDevis025::PERIODICITES) as $p) {
                $apercu[$p] = CalculDevis025::montantParPeriode($lignes, $p);
            }
        }
        return view('devis025.show', [
            'devis' => $d, 'lignes' => $lignes, 'peutEcrire' => $peutEcrire, 'statutEffectif' => $d->statutEffectif(),
            'opportunite' => $d->opportunite_id === null ? null : Opportunite::query()->find((int) $d->opportunite_id),
            'contrat' => $d->contrat_id === null ? null : ContratClient::query()->find((int) $d->contrat_id),
            'parent' => $d->devis_parent_id === null ? null : DevisCommercial025::query()->find((int) $d->devis_parent_id),
            'recurrent' => $recurrent, 'apercu' => $apercu,
            'periodiciteSuggeree' => CalculDevis025::periodiciteSuggeree($lignes),
            'ponctuel' => CalculDevis025::totalPonctuel($lignes),
            'peutConvertir' => $peutEcrire && $d->statut === 'accepte' && $d->contrat_id === null && $recurrent
                && ModulesSocietes022::autoriseDansSociete($request->user(), $societe, 'contrats', true),
            'peutCreerClient' => Gate::forUser($request->user())->allows('create', Client::class)
                && ModulesSocietes022::autoriseDansSociete($request->user(), $societe, 'clients', true),
            'prospect' => $d->prospect_id === null ? null : Prospect::query()->find((int) $d->prospect_id),
            'clients' => $d->client_id === null && $peutEcrire ? Client::query()->where('actif', 1)->orderBy('nom')->limit(500)->get(['id', 'code', 'nom']) : collect(),
        ]);
    }

    public function edit(Request $request, int $devis, DevisCommerciaux025 $service): View|RedirectResponse
    {
        abort_unless(AccesDevis025::ecrire($request->user()), 403);
        $d = DevisCommercial025::query()->findOrFail($devis);
        if ($d->statut !== 'brouillon') {
            return redirect()->route('commercial.devis.show', $devis)->withErrors(['devis' => 'Seul un devis en brouillon se modifie : créez une révision.']);
        }
        $valeurs = ['objet' => $d->objet, 'opportunite_id' => $d->opportunite_id, 'prospect_id' => $d->prospect_id,
            'client_id' => $d->client_id, 'commercial_id' => $d->commercial_id, 'date_devis' => (string) $d->date_devis,
            'date_validite' => (string) $d->date_validite, 'conditions' => $d->conditions,
            'lignes' => array_map(static fn (array $l): array => $l + [
                'tva_pourcent' => (string) BigDecimal::of((string) $l['tva_taux'])->multipliedBy('100')->toScale(2, RoundingMode::HalfUp),
            ], $service->lignes($devis))];
        return view('devis025.formulaire', $this->donneesFormulaire($request) + ['devis' => $d, 'valeurs' => $valeurs]);
    }

    public function update(EnregistrerDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        [$entete, $lignes] = $request->donnees();
        $d = $service->modifier($request->user(), $devis, $entete, $lignes);
        return redirect()->route('commercial.devis.show', $d->id)->with('succes', 'Devis '.$d->numero.' mis à jour.');
    }

    public function envoyer(Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->envoyer($request->user(), $devis);
        return $this->retour($devis, 'Devis marqué comme envoyé.');
    }

    public function accepter(AccepterDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->accepter($request->user(), $devis, $request->validated());
        return $this->retour($devis, 'Devis accepté. Vous pouvez maintenant le convertir en contrat.');
    }

    public function refuser(RefuserDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->refuser($request->user(), $devis, (string) $request->validated('motif'), $request->boolean('opportunite_perdue'));
        return $this->retour($devis, 'Devis refusé par le client.');
    }

    public function annuler(AnnulerDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->annuler($request->user(), $devis, (string) $request->validated('motif'));
        return $this->retour($devis, 'Devis annulé.');
    }

    public function dupliquer(Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $copie = $service->dupliquer($request->user(), $devis);
        return redirect()->route('commercial.devis.edit', $copie->id)
            ->with('succes', 'Révision '.$copie->numero.' créée en brouillon : ajustez-la puis envoyez-la.');
    }

    public function convertir(ConvertirDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $contrat = $service->convertir($request->user(), $devis, $request->validated() + ['creer_client' => $request->boolean('creer_client')]);
        return redirect()->route('contrats.show', $contrat->id)->with('succes', 'Contrat '.$contrat->reference.' créé en brouillon à partir du devis.');
    }

    public function imprimer(Request $request, int $devis, DevisCommerciaux025 $service): View
    {
        abort_unless(AccesDevis025::voir($request->user()), 403);
        $d = $service->requete([])->where('devis_commerciaux_025.id', $devis)->firstOrFail();
        $societe = SocieteActive::id($request->user());
        $prospect = $d->prospect_id === null ? null : Prospect::query()->find((int) $d->prospect_id);
        $client = $d->client_id === null ? null : Client::query()->find((int) $d->client_id);
        return view('devis025.imprimer', [
            'devis' => $d, 'lignes' => $service->lignes($devis), 'statutEffectif' => $d->statutEffectif(),
            'societeNom' => (string) DB::table('societes')->where('id', $societe)->value('nom'),
            'destinataire' => $client ?? $prospect,
            'contactNom' => $prospect?->contact_nom,
        ]);
    }

    private function retour(int $devis, string $message): RedirectResponse
    {
        return redirect()->route('commercial.devis.show', $devis)->with('succes', $message);
    }

    /** @return array<string, mixed> */
    private function donneesFormulaire(Request $request): array
    {
        $societe = SocieteActive::id($request->user());
        return [
            'opportunites' => DB::table('opportunites as o')->join('prospects as p', 'p.id', '=', 'o.prospect_id')
                ->where('o.societe_id', $societe)->whereNotIn('o.etape', ['gagne', 'perdu'])
                ->orderByDesc('o.id')->limit(200)->get(['o.id', 'o.titre', 'p.nom as prospect']),
            'prospects' => Prospect::query()->orderBy('nom')->limit(300)->get(['id', 'nom']),
            'clients' => Client::query()->where('actif', 1)->orderBy('nom')->limit(500)->get(['id', 'code', 'nom']),
            'commerciaux' => DB::table('commerciaux')->where('societe_id', $societe)->where('actif', 1)->orderBy('nom')->get(['id', 'nom']),
            'catalogue' => DB::table('catalogue_references_021')->where('societe_id', $societe)->where('actif', 1)
                ->orderBy('nom')->limit(500)->get(['id', 'code', 'nom', 'frequence', 'prix_ht', 'tva_taux']),
            'frequences' => CalculDevis025::FREQUENCES,
        ];
    }
}
```

### FILE: app/Http/Controllers/PipelineGroupe025Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\DevisCommerciaux025;
use App\Support\AccesDevis025;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class PipelineGroupe025Controller extends Controller
{
    public function index(Request $request, DevisCommerciaux025 $service): View
    {
        abort_unless(AccesDevis025::consulterGroupe($request->user()), 403);
        $request->validate(['annee' => ['nullable', 'integer', 'between:2000,2100']]);
        $annee = $request->integer('annee', (int) date('Y'));
        return view('devis025.groupe', ['annee' => $annee, 'synthese' => $service->syntheseGroupe($annee)]);
    }
}
```

### FILE: routes/devis025.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\DevisCommerciaux025Controller as Devis;
use App\Http\Controllers\PipelineGroupe025Controller;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par bootstrap/app.php (then:) avec le groupe « web ». Même chaîne que routes/web.php.
// Les noms « commercial.devis.* » rattachent ces routes au module « commercial » du commutateur 022.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class])->group(function (): void {
    Route::middleware('throttle:60,1')->prefix('commercial/devis')->name('commercial.devis.')->group(function (): void {
        Route::get('/', [Devis::class, 'index'])->name('index');
        Route::get('/nouveau', [Devis::class, 'create'])->name('create');
        Route::post('/', [Devis::class, 'store'])->name('store');
        Route::get('/{devis}', [Devis::class, 'show'])->whereNumber('devis')->name('show');
        Route::get('/{devis}/modifier', [Devis::class, 'edit'])->whereNumber('devis')->name('edit');
        Route::put('/{devis}', [Devis::class, 'update'])->whereNumber('devis')->name('update');
        Route::post('/{devis}/envoyer', [Devis::class, 'envoyer'])->whereNumber('devis')->name('envoyer');
        Route::post('/{devis}/accepter', [Devis::class, 'accepter'])->whereNumber('devis')->name('accepter');
        Route::post('/{devis}/refuser', [Devis::class, 'refuser'])->whereNumber('devis')->name('refuser');
        Route::post('/{devis}/annuler', [Devis::class, 'annuler'])->whereNumber('devis')->name('annuler');
        Route::post('/{devis}/dupliquer', [Devis::class, 'dupliquer'])->whereNumber('devis')->name('dupliquer');
        Route::post('/{devis}/convertir', [Devis::class, 'convertir'])->whereNumber('devis')->name('convertir');
        Route::get('/{devis}/imprimer', [Devis::class, 'imprimer'])->whereNumber('devis')->name('imprimer');
    });
    Route::middleware('throttle:30,1')->prefix('groupe/pipeline')->name('pipeline025.')->group(function (): void {
        Route::get('/', [PipelineGroupe025Controller::class, 'index'])->name('index');
    });
});
```

### FILE: bootstrap/app.php | MODE: replace
```php
<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Routes complémentaires (023 refacturation interne, 024 mandats de service, 025 devis), chargées si présentes.
            foreach (['refacturation023.php', 'mandats024.php', 'devis025.php'] as $fichier) {
                if (is_file(base_path('routes/'.$fichier))) {
                    Route::middleware('web')->group(base_path('routes/'.$fichier));
                }
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
    $middleware->redirectGuestsTo('/connexion');
})
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
```

### FILE: resources/views/devis025/index.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Devis commerciaux')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
<main class="d25-page">
    <div class="d25-entete">
        <h1>Devis commerciaux</h1>
        @if($peutEcrire)<a class="d25-bouton" href="{{ route('commercial.devis.create') }}">Nouveau devis</a>@endif
    </div>
    <p class="d25-note">Cycle de vente : brouillon → envoyé → accepté (signature) → contrat. Les devis historiques de la V2 restent consultables dans le module Commercial.</p>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="d25-kpis" aria-label="Indicateurs {{ $annee }}">
        <div><span>Devis émis {{ $annee }}</span><strong>{{ $synthese['envoyes'] }}</strong></div>
        <div><span>En cours</span><strong>{{ $synthese['en_cours'] }}</strong><small>{{ \App\Support\Montant::afficher($synthese['montant_en_cours']) }} HT</small></div>
        <div><span>À relancer (validité ≤ 7 j)</span><strong>{{ $synthese['a_relancer'] }}</strong></div>
        <div><span>Acceptés</span><strong>{{ $synthese['acceptes'] }}</strong><small>{{ \App\Support\Montant::afficher($synthese['montant_signe']) }} HT</small></div>
        <div><span>Taux de transformation</span><strong>{{ $synthese['taux'] === null ? '—' : $synthese['taux'].' %' }}</strong><small>acceptés / (acceptés + refusés + expirés)</small></div>
        <div><span>Récurrent signé</span><strong>{{ \App\Support\Montant::afficher($synthese['recurrent_mensuel_signe']) }}</strong><small>par mois, HT</small></div>
    </section>

    <section class="d25-panel">
        <form method="GET" action="{{ route('commercial.devis.index') }}" class="d25-filtres">
            <label>Année<input type="number" name="annee" min="2000" max="2100" value="{{ request()->has('annee') ? request('annee') : $annee }}" placeholder="Toutes"></label>
            <label>Statut
                <select name="statut"><option value="">Tous</option>
                    @foreach($statuts as $s)<option value="{{ $s }}" @selected(($filtres['statut'] ?? '') === $s)>{{ \App\Models\DevisCommercial025::LIBELLES[$s] ?? ucfirst($s) }}</option>@endforeach
                </select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}" placeholder="Numéro ou objet"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Numéro</th><th>Date</th><th>Destinataire</th><th>Objet</th><th>Total HT</th><th>Validité</th><th>Statut</th></tr></thead>
            <tbody>
            @forelse($devis as $d)
                <tr>
                    <td><a href="{{ route('commercial.devis.show', $d->id) }}">{{ $d->numero }}</a>@if($d->revision > 1) <small>(rév. {{ $d->revision }})</small>@endif</td>
                    <td>{{ $d->date_devis }}</td>
                    <td>{{ $d->client_nom ?? $d->prospect_nom ?? '—' }}</td>
                    <td>{{ $d->objet }}</td>
                    <td>{{ \App\Support\Montant::afficher($d->total_ht) }}</td>
                    <td>{{ $d->date_validite }}</td>
                    <td><span class="d25-statut d25-statut-{{ $d->statutEffectif() }}">{{ \App\Models\DevisCommercial025::LIBELLES[$d->statutEffectif()] ?? $d->statutEffectif() }}</span></td>
                </tr>
            @empty
                <tr><td colspan="7">Aucun devis pour ces critères.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $devis->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/devis025/formulaire.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', $devis === null ? 'Nouveau devis' : 'Modifier '.$devis->numero)
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php
    $v = fn (string $k, $defaut = '') => old($k, $valeurs[$k] ?? $defaut);
    $lignes = old('lignes', $valeurs['lignes'] ?? []);
    if (count($lignes) === 0) { $lignes = array_fill(0, 3, ['frequence' => 'ponctuel', 'quantite' => '1', 'remise_pourcent' => '0', 'tva_pourcent' => '20']); }
@endphp
<main class="d25-page">
    <h1>{{ $devis === null ? 'Nouveau devis' : 'Modifier le devis '.$devis->numero }}</h1>
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $devis === null ? route('commercial.devis.store') : route('commercial.devis.update', $devis->id) }}" class="d25-form" id="d25-form">
        @csrf
        @if($devis !== null) @method('PUT') @endif
        <section class="d25-panel d25-grille">
            <label class="d25-large">Objet du devis<input type="text" name="objet" maxlength="200" value="{{ $v('objet') }}" required></label>
            <label>Opportunité
                <select name="opportunite_id"><option value="">—</option>
                    @foreach($opportunites as $o)<option value="{{ $o->id }}" @selected((int) $v('opportunite_id') === (int) $o->id)>{{ $o->titre }} ({{ $o->prospect }})</option>@endforeach
                </select></label>
            <label>Prospect
                <select name="prospect_id"><option value="">—</option>
                    @foreach($prospects as $p)<option value="{{ $p->id }}" @selected((int) $v('prospect_id') === (int) $p->id)>{{ $p->nom }}</option>@endforeach
                </select></label>
            <label>Client existant
                <select name="client_id"><option value="">—</option>
                    @foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) $v('client_id') === (int) $c->id)>{{ $c->nom }} ({{ $c->code }})</option>@endforeach
                </select></label>
            <label>Commercial
                <select name="commercial_id"><option value="">—</option>
                    @foreach($commerciaux as $c)<option value="{{ $c->id }}" @selected((int) $v('commercial_id') === (int) $c->id)>{{ $c->nom }}</option>@endforeach
                </select></label>
            <label>Date du devis<input type="date" name="date_devis" value="{{ $v('date_devis') }}" required></label>
            <label>Valable jusqu’au<input type="date" name="date_validite" value="{{ $v('date_validite') }}" required></label>
            <p class="d25-note d25-large">Choisissez une opportunité, ou un prospect, ou un client. Une opportunité renseigne automatiquement le prospect.</p>
        </section>

        <section class="d25-panel">
            <h2>Lignes</h2>
            <div class="d25-scroll"><table class="d25-table" id="d25-lignes">
                <thead><tr><th>Catalogue</th><th>Désignation</th><th>Fréquence</th><th>Qté</th><th>Prix unitaire HT</th><th>Remise %</th><th>TVA %</th><th>Total HT*</th><th></th></tr></thead>
                <tbody>
                @foreach($lignes as $i => $l)
                    @include('devis025.ligne', ['i' => $i, 'l' => $l, 'catalogue' => $catalogue, 'frequences' => $frequences])
                @endforeach
                </tbody>
            </table></div>
            <p><button type="button" id="d25-ajouter">Ajouter une ligne</button></p>
            <p class="d25-note">Fréquence : « ponctuel » = facturé une fois ; mensuel, trimestriel ou annuel = alimente le contrat. * Total indicatif ; le total officiel (arrondi au centime, ligne par ligne) est calculé à l’enregistrement.</p>
            <p class="d25-total">Total HT indicatif : <strong id="d25-total">0</strong></p>
        </section>

        <section class="d25-panel">
            <label class="d25-large">Conditions (paiement, délais, garanties)<textarea name="conditions" rows="4" maxlength="5000">{{ $v('conditions') }}</textarea></label>
        </section>
        <p><button type="submit" class="d25-bouton">Enregistrer le brouillon</button>
            <a href="{{ $devis === null ? route('commercial.devis.index') : route('commercial.devis.show', $devis->id) }}">Annuler</a></p>
    </form>
    <template id="d25-modele">@include('devis025.ligne', ['i' => '__INDEX__', 'l' => ['frequence' => 'ponctuel', 'quantite' => '1', 'remise_pourcent' => '0', 'tva_pourcent' => '20'], 'catalogue' => $catalogue, 'frequences' => $frequences])</template>
</main>
<script>
(function () {
    var corps = document.querySelector('#d25-lignes tbody');
    var modele = document.getElementById('d25-modele');
    var prochain = corps.querySelectorAll('tr').length;
    function num(v) { var n = parseFloat(String(v).replace(',', '.')); return isNaN(n) ? 0 : n; }
    function recalculer() {
        var total = 0;
        corps.querySelectorAll('tr').forEach(function (tr) {
            var q = num(tr.querySelector('[data-champ=quantite]').value), p = num(tr.querySelector('[data-champ=prix]').value), r = num(tr.querySelector('[data-champ=remise]').value);
            var ht = Math.round(q * p * (100 - r)) / 100;
            tr.querySelector('[data-champ=total]').textContent = ht.toLocaleString('fr-FR');
            total += ht;
        });
        document.getElementById('d25-total').textContent = total.toLocaleString('fr-FR') + ' Ar';
    }
    corps.addEventListener('input', recalculer);
    corps.addEventListener('change', function (e) {
        if (e.target.matches('[data-champ=catalogue]')) {
            var o = e.target.selectedOptions[0], tr = e.target.closest('tr');
            if (o && o.value) {
                tr.querySelector('[data-champ=designation]').value = o.dataset.nom;
                tr.querySelector('[data-champ=frequence]').value = o.dataset.frequence;
                tr.querySelector('[data-champ=prix]').value = o.dataset.prix;
                tr.querySelector('[data-champ=tva]').value = o.dataset.tva;
            }
        }
        recalculer();
    });
    corps.addEventListener('click', function (e) {
        if (e.target.matches('[data-supprimer]')) { e.target.closest('tr').remove(); recalculer(); }
    });
    document.getElementById('d25-ajouter').addEventListener('click', function () {
        corps.insertAdjacentHTML('beforeend', modele.innerHTML.replace(/__INDEX__/g, String(prochain++)));
        recalculer();
    });
    recalculer();
})();
</script>
@endsection
```

### FILE: resources/views/devis025/ligne.blade.php | MODE: create
```blade
<tr>
    <td><select name="lignes[{{ $i }}][catalogue_reference_id]" data-champ="catalogue" aria-label="Référence du catalogue">
        <option value="">—</option>
        @foreach($catalogue as $c)<option value="{{ $c->id }}" data-nom="{{ $c->nom }}" data-frequence="{{ $c->frequence }}" data-prix="{{ $c->prix_ht }}" data-tva="{{ rtrim(rtrim(number_format((float) $c->tva_taux * 100, 2, '.', ''), '0'), '.') }}" @selected((int) ($l['catalogue_reference_id'] ?? 0) === (int) $c->id)>{{ $c->code }} — {{ $c->nom }}</option>@endforeach
    </select></td>
    <td><input type="text" name="lignes[{{ $i }}][designation]" data-champ="designation" maxlength="200" value="{{ $l['designation'] ?? '' }}" aria-label="Désignation"></td>
    <td><select name="lignes[{{ $i }}][frequence]" data-champ="frequence" aria-label="Fréquence">
        @foreach($frequences as $f)<option value="{{ $f }}" @selected(($l['frequence'] ?? 'ponctuel') === $f)>{{ $f }}</option>@endforeach
    </select></td>
    <td><input type="text" inputmode="decimal" name="lignes[{{ $i }}][quantite]" data-champ="quantite" value="{{ $l['quantite'] ?? '1' }}" aria-label="Quantité" size="6"></td>
    <td><input type="text" inputmode="decimal" name="lignes[{{ $i }}][prix_unitaire_ht]" data-champ="prix" value="{{ $l['prix_unitaire_ht'] ?? '' }}" aria-label="Prix unitaire HT" size="12"></td>
    <td><input type="text" inputmode="decimal" name="lignes[{{ $i }}][remise_pourcent]" data-champ="remise" value="{{ $l['remise_pourcent'] ?? '0' }}" aria-label="Remise en pourcentage" size="5"></td>
    <td><input type="text" inputmode="decimal" name="lignes[{{ $i }}][tva_pourcent]" data-champ="tva" value="{{ $l['tva_pourcent'] ?? '20' }}" aria-label="TVA en pourcentage" size="5"></td>
    <td data-champ="total">0</td>
    <td><button type="button" data-supprimer aria-label="Supprimer la ligne">×</button></td>
</tr>
```

### FILE: resources/views/devis025/show.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Devis '.$devis->numero)
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <div class="d25-entete">
        <h1>Devis {{ $devis->numero }} @if($devis->revision > 1)<small>(révision {{ $devis->revision }})</small>@endif</h1>
        <span class="d25-statut d25-statut-{{ $statutEffectif }}">{{ \App\Models\DevisCommercial025::LIBELLES[$statutEffectif] ?? $statutEffectif }}</span>
    </div>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="d25-panel">
        <dl class="d25-dl">
            <dt>Objet</dt><dd>{{ $devis->objet }}</dd>
            <dt>Destinataire</dt><dd>{{ $devis->client_nom ?? $devis->prospect_nom ?? '—' }}</dd>
            <dt>Date / validité</dt><dd>{{ $devis->date_devis }} → {{ $devis->date_validite }}</dd>
            @if($devis->date_envoi)<dt>Envoyé le</dt><dd>{{ $devis->date_envoi }}</dd>@endif
            @if($devis->statut === 'accepte')<dt>Accepté</dt><dd>le {{ $devis->date_decision }} par {{ $devis->signataire_client }}@if($devis->reference_bon_commande) — bon de commande {{ $devis->reference_bon_commande }}@endif</dd>@endif
            @if(in_array($devis->statut, ['refuse', 'annule'], true))<dt>{{ $devis->statut === 'refuse' ? 'Refusé' : 'Annulé' }}</dt><dd>le {{ $devis->date_decision }} — {{ $devis->motif_decision }}</dd>@endif
            @if($opportunite)<dt>Opportunité</dt><dd><a href="{{ route('commercial.opportunites.show', $opportunite->id) }}">{{ $opportunite->titre }}</a> ({{ $opportunite->etape }})</dd>@endif
            @if($parent)<dt>Révision de</dt><dd><a href="{{ route('commercial.devis.show', $parent->id) }}">{{ $parent->numero }}</a></dd>@endif
            @if($contrat)<dt>Contrat</dt><dd><a href="{{ route('contrats.show', $contrat->id) }}">{{ $contrat->reference }}</a> ({{ $contrat->statut }})</dd>@endif
        </dl>
    </section>

    <section class="d25-panel">
        <h2>Lignes</h2>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>#</th><th>Désignation</th><th>Fréquence</th><th>Qté</th><th>Prix unitaire HT</th><th>Remise</th><th>TVA</th><th>Total HT</th></tr></thead>
            <tbody>
            @foreach($lignes as $l)
                <tr><td>{{ $l['ordre'] }}</td><td>{{ $l['designation'] }}</td><td>{{ $l['frequence'] }}</td><td>{{ $l['quantite'] }}</td>
                    <td>{{ $m($l['prix_unitaire_ht']) }}</td><td>{{ $l['remise_pourcent'] }} %</td>
                    <td>{{ rtrim(rtrim(number_format((float) $l['tva_taux'] * 100, 2, '.', ''), '0'), '.') }} %</td><td>{{ $m($l['total_ht']) }}</td></tr>
            @endforeach
            </tbody>
            <tfoot>
                <tr><th colspan="7">Total HT</th><th>{{ $m($devis->total_ht) }}</th></tr>
                <tr><th colspan="7">TVA</th><th>{{ $m($devis->total_tva) }}</th></tr>
                <tr><th colspan="7">Total TTC</th><th>{{ $m($devis->total_ttc) }}</th></tr>
            </tfoot>
        </table></div>
        @if($devis->conditions)<h3>Conditions</h3><p class="d25-pre">{{ $devis->conditions }}</p>@endif
    </section>

    <section class="d25-panel">
        <h2>Actions</h2>
        <p class="d25-actions"><a class="d25-bouton" href="{{ route('commercial.devis.imprimer', $devis->id) }}" target="_blank" rel="noopener">Imprimer / PDF</a>
        @if($peutEcrire && $devis->statut === 'brouillon')
            <a class="d25-bouton" href="{{ route('commercial.devis.edit', $devis->id) }}">Modifier</a>
        @endif</p>

        @if($peutEcrire)
        @if($devis->statut === 'brouillon')
            <form method="POST" action="{{ route('commercial.devis.envoyer', $devis->id) }}" class="d25-inline">@csrf<button type="submit">Marquer comme envoyé au client</button></form>
        @endif

        @if($devis->statut === 'envoye')
            <form method="POST" action="{{ route('commercial.devis.accepter', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Enregistrer l’acceptation (signature)</h3>
                <label>Date d’acceptation<input type="date" name="date_decision" value="{{ old('date_decision', now()->toDateString()) }}" required></label>
                <label>Signataire côté client<input type="text" name="signataire_client" maxlength="150" value="{{ old('signataire_client') }}" required></label>
                <label>Bon de commande (facultatif)<input type="text" name="reference_bon_commande" maxlength="60" value="{{ old('reference_bon_commande') }}"></label>
                <button type="submit">Accepter le devis</button>
            </form>
            <form method="POST" action="{{ route('commercial.devis.refuser', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Enregistrer un refus</h3>
                <label>Motif<input type="text" name="motif" minlength="5" maxlength="200" required></label>
                @if($opportunite)<label class="d25-case"><input type="checkbox" name="opportunite_perdue" value="1"> Marquer aussi l’opportunité comme perdue</label>@endif
                <button type="submit">Refuser</button>
            </form>
        @endif

        @if(in_array($devis->statut, ['brouillon', 'envoye'], true))
            <form method="POST" action="{{ route('commercial.devis.annuler', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Annuler le devis</h3>
                <label>Motif<input type="text" name="motif" minlength="5" maxlength="200" required></label>
                <button type="submit">Annuler</button>
            </form>
        @endif

        <form method="POST" action="{{ route('commercial.devis.dupliquer', $devis->id) }}" class="d25-inline">@csrf
            <button type="submit">Créer une révision (copie en brouillon)</button></form>

        @if($devis->statut === 'accepte' && $devis->contrat_id === null)
            @if(! $recurrent)
                <p class="d25-note">Ce devis ne contient que des lignes ponctuelles : il n’y a pas de contrat à créer. Facturez directement ({{ $m($ponctuel) }} HT).</p>
            @elseif($peutConvertir)
            <form method="POST" action="{{ route('commercial.devis.convertir', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Convertir en contrat</h3>
                <label>Périodicité de facturation
                    <select name="periodicite">
                        @foreach($apercu as $p => $montant)<option value="{{ $p }}" @selected(old('periodicite', $periodiciteSuggeree) === $p)>{{ $p }} — {{ $m($montant) }} HT par période</option>@endforeach
                    </select></label>
                <label>Début du contrat<input type="date" name="date_debut" value="{{ old('date_debut', now()->toDateString()) }}" required></label>
                <label>Fin (facultatif)<input type="date" name="date_fin" value="{{ old('date_fin') }}"></label>
                <label>Référence du contrat<input type="text" name="reference" maxlength="60" value="{{ old('reference', 'CTR-'.substr($devis->numero, 4)) }}"></label>
                @if($devis->client_id === null)
                    <label>Client existant
                        <select name="client_id"><option value="">—</option>
                            @foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) old('client_id') === (int) $c->id)>{{ $c->nom }} ({{ $c->code }})</option>@endforeach
                        </select></label>
                    @if($peutCreerClient)
                        <label class="d25-case"><input type="checkbox" name="creer_client" value="1" @checked(old('creer_client'))> Ou créer le client à partir du prospect</label>
                        <label>Code du nouveau client<input type="text" name="client_code" maxlength="20" value="{{ old('client_code') }}"></label>
                        <label>Nom du client<input type="text" name="client_nom" maxlength="200" value="{{ old('client_nom', $prospect?->nom) }}"></label>
                    @else
                        <p class="d25-note">La création d’un client est réservée à la direction : choisissez un client existant ou demandez sa création.</p>
                    @endif
                @endif
                @if(\Brick\Math\BigDecimal::of($ponctuel)->isGreaterThan(0))<p class="d25-note">Les lignes ponctuelles ({{ $m($ponctuel) }} HT) ne sont pas incluses dans le contrat ; elles seront mentionnées dans ses notes.</p>@endif
                <button type="submit">Créer le contrat (brouillon)</button>
            </form>
            @else
                <p class="d25-note">La conversion en contrat requiert les droits d’écriture sur le module Contrats ; demandez à la direction de la société.</p>
            @endif
        @endif
        @endif
    </section>
</main>
@endsection
```

### FILE: resources/views/devis025/imprimer.blade.php | MODE: create
```blade
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Devis {{ $devis->numero }}</title>
<style>
    body{font-family:Arial,Helvetica,sans-serif;color:#1c2733;margin:0;padding:28px;font-size:13px;line-height:1.45}
    .tete{display:flex;justify-content:space-between;gap:20px;border-bottom:2px solid #243e61;padding-bottom:12px;margin-bottom:18px}
    h1{margin:0;font-size:22px;color:#243e61}
    table{width:100%;border-collapse:collapse;margin-top:12px}
    th,td{border:1px solid #ccd3da;padding:7px 8px;text-align:left;vertical-align:top}
    th{background:#eef2f6;font-size:12px}
    td.n,th.n{text-align:right;white-space:nowrap}
    .totaux{margin-left:auto;width:320px}
    .totaux td{border:none;border-bottom:1px solid #e2e6ea}
    .fort td{font-weight:700;font-size:15px;border-top:2px solid #243e61}
    .zone{display:flex;gap:20px;margin-top:26px}
    .zone>div{flex:1;border:1px solid #ccd3da;padding:10px;min-height:90px}
    .statut{display:inline-block;border:1px solid #9aa7b4;padding:2px 8px;border-radius:4px;font-size:12px}
    .pre{white-space:pre-wrap}
    .actions{margin-bottom:16px}
    button{padding:8px 14px;border:1px solid #243e61;background:#243e61;color:#fff;border-radius:5px;cursor:pointer}
    @media print{.actions{display:none}body{padding:0}}
</style>
</head>
<body>
<div class="actions"><button type="button" onclick="window.print()">Imprimer / enregistrer en PDF</button></div>
<div class="tete">
    <div><h1>DEVIS {{ $devis->numero }}</h1><div>@if($devis->revision > 1)Révision {{ $devis->revision }} — @endif<span class="statut">{{ \App\Models\DevisCommercial025::LIBELLES[$statutEffectif] ?? $statutEffectif }}</span></div></div>
    <div style="text-align:right"><strong>{{ $societeNom }}</strong><br>Date : {{ $devis->date_devis }}<br>Valable jusqu’au : {{ $devis->date_validite }}</div>
</div>
<p><strong>Destinataire :</strong> {{ $destinataire?->nom ?? '—' }}@if($contactNom) — à l’attention de {{ $contactNom }}@endif
@if($destinataire?->telephone)<br>Tél. : {{ $destinataire->telephone }}@endif @if($destinataire?->email)<br>E-mail : {{ $destinataire->email }}@endif</p>
<p><strong>Objet :</strong> {{ $devis->objet }}</p>
<table>
    <thead><tr><th>#</th><th>Désignation</th><th>Fréquence</th><th class="n">Qté</th><th class="n">Prix unitaire HT</th><th class="n">Remise</th><th class="n">TVA</th><th class="n">Total HT</th></tr></thead>
    <tbody>
    @foreach($lignes as $l)
        <tr><td>{{ $l['ordre'] }}</td><td>{{ $l['designation'] }}</td><td>{{ $l['frequence'] }}</td><td class="n">{{ $l['quantite'] }}</td>
            <td class="n">{{ \App\Support\Montant::afficher($l['prix_unitaire_ht']) }}</td><td class="n">{{ $l['remise_pourcent'] }} %</td>
            <td class="n">{{ rtrim(rtrim(number_format((float) $l['tva_taux'] * 100, 2, '.', ''), '0'), '.') }} %</td>
            <td class="n">{{ \App\Support\Montant::afficher($l['total_ht']) }}</td></tr>
    @endforeach
    </tbody>
</table>
<table class="totaux">
    <tr><td>Total HT</td><td class="n">{{ \App\Support\Montant::afficher($devis->total_ht) }}</td></tr>
    <tr><td>TVA</td><td class="n">{{ \App\Support\Montant::afficher($devis->total_tva) }}</td></tr>
    <tr class="fort"><td>Total TTC</td><td class="n">{{ \App\Support\Montant::afficher($devis->total_ttc) }}</td></tr>
</table>
@if($devis->conditions)<p><strong>Conditions</strong></p><p class="pre">{{ $devis->conditions }}</p>@endif
<div class="zone">
    <div><strong>Pour {{ $societeNom }}</strong><br>Nom, date et signature :</div>
    <div><strong>Bon pour accord — le client</strong><br>Nom, date, cachet et signature :</div>
</div>
</body>
</html>
```

### FILE: resources/views/devis025/groupe.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Pipeline commercial du groupe')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <h1>Pipeline commercial du groupe</h1>
    <p class="d25-note">Devis commerciaux natifs de chaque société, pour l’année choisie. Chaque société vend à ses propres clients : ces chiffres ne contiennent aucune refacturation interne. Le taux de transformation est calculé sur les devis décidés (acceptés, refusés ou expirés).</p>
    <section class="d25-panel">
        <form method="GET" action="{{ route('pipeline025.index') }}" class="d25-filtres">
            <label>Année<input type="number" name="annee" min="2000" max="2100" value="{{ $annee }}" required></label>
            <button type="submit">Afficher</button>
        </form>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Société</th><th>Émis</th><th>En cours</th><th>Montant en cours HT</th><th>Acceptés</th><th>Refusés</th><th>Expirés</th><th>Taux</th><th>Signé HT</th><th>Récurrent / mois</th></tr></thead>
            <tbody>
            @forelse($synthese['lignes'] as $l)
                <tr><td>{{ $l['nom'] }} ({{ $l['code'] }})</td><td>{{ $l['envoyes'] }}</td><td>{{ $l['en_cours'] }}</td><td>{{ $m($l['montant_en_cours']) }}</td>
                    <td>{{ $l['acceptes'] }}</td><td>{{ $l['refuses'] }}</td><td>{{ $l['expires'] }}</td>
                    <td>{{ $l['taux'] === null ? '—' : $l['taux'].' %' }}</td><td>{{ $m($l['montant_signe']) }}</td><td>{{ $m($l['recurrent_mensuel_signe']) }}</td></tr>
            @empty
                <tr><td colspan="10">Aucune société.</td></tr>
            @endforelse
            </tbody>
            <tfoot><tr><th>Groupe</th><th>{{ $synthese['total']['envoyes'] }}</th><th>{{ $synthese['total']['en_cours'] }}</th><th>{{ $m($synthese['total']['montant_en_cours']) }}</th>
                <th>{{ $synthese['total']['acceptes'] }}</th><th>{{ $synthese['total']['refuses'] }}</th><th>{{ $synthese['total']['expires'] }}</th>
                <th>{{ $synthese['total']['taux'] === null ? '—' : $synthese['total']['taux'].' %' }}</th><th>{{ $m($synthese['total']['montant_signe']) }}</th><th>{{ $m($synthese['total']['recurrent_mensuel_signe']) }}</th></tr></tfoot>
        </table></div>
    </section>
</main>
@endsection
```

### FILE: public/css/fortitude025.css | MODE: create
```css
/* Mandats de service. */
.d25-page{max-width:1250px;margin:auto;padding:25px 20px 60px;color:#253346}
.d25-page h1{font-size:1.65rem;margin:0 0 8px;font-weight:760}
.d25-note{color:#59687b;font-size:.91rem;line-height:1.55}
.d25-ok{background:#e8f5ec;border:1px solid #b9dcc4;border-radius:7px;padding:10px 13px}
.d25-err{background:#fdecec;border:1px solid #f0bcbc;border-radius:7px;padding:8px 13px}
.d25-err p{margin:4px 0}
.d25-panel{background:#fff;border:1px solid #dde2e7;border-radius:9px;padding:18px;margin-top:17px}
.d25-inline{display:flex;gap:9px;align-items:center;flex-wrap:wrap}
.d25-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;align-items:end}
.d25-form label{display:flex;flex-direction:column;gap:5px;font-size:.88rem;font-weight:600}
.d25-wide{grid-column:1/-1}
.d25-page input,.d25-page select{border:1px solid #ccd5dc;border-radius:6px;padding:8px;background:#fff;color:#253346;max-width:100%}
.d25-page button{border:1px solid #233852;background:#243e61;color:#fff;border-radius:6px;padding:8px 12px;cursor:pointer}
.d25-scroll{overflow-x:auto}
.d25-table{width:100%;border-collapse:collapse;margin-top:12px;font-size:.9rem}
.d25-table td,.d25-table th{border-bottom:1px solid #e9ecef;padding:10px;text-align:left}
.d25-table th{color:#607083;font-size:.78rem;text-transform:uppercase;letter-spacing:.025em}
.d25-table tfoot th{color:#253346;font-size:.9rem;border-top:2px solid #cfd6dd}

.d25-revoque td:last-child{text-decoration:none}
@media(max-width:720px){.d25-page{padding:16px 10px}}
.d25-entete{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
.d25-bouton{display:inline-block;border:1px solid #233852;background:#243e61;color:#fff;border-radius:6px;padding:8px 12px;text-decoration:none}
.d25-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;margin-top:14px}
.d25-kpis div{background:#fff;border:1px solid #dde2e7;border-radius:9px;padding:12px;display:flex;flex-direction:column;gap:3px}
.d25-kpis span{font-size:.8rem;color:#607083}.d25-kpis strong{font-size:1.35rem}.d25-kpis small{color:#607083;font-size:.75rem}
.d25-filtres{display:flex;gap:12px;align-items:end;flex-wrap:wrap}
.d25-filtres label,.d25-bloc label{display:flex;flex-direction:column;gap:4px;font-size:.88rem;font-weight:600}
.d25-grille{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px}
.d25-grille label,.d25-form label{display:flex;flex-direction:column;gap:5px;font-size:.88rem;font-weight:600}
.d25-large{grid-column:1/-1}
.d25-form textarea{border:1px solid #ccd5dc;border-radius:6px;padding:8px;width:100%;box-sizing:border-box}
.d25-bloc{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;align-items:end;border-top:1px solid #e3e7ea;margin-top:14px;padding-top:12px}
.d25-bloc h3{grid-column:1/-1;margin:0;font-size:1rem}
.d25-case{flex-direction:row!important;align-items:center;font-weight:500!important}
.d25-dl{display:grid;grid-template-columns:max-content 1fr;gap:6px 18px;margin:0}.d25-dl dt{color:#607083}.d25-dl dd{margin:0}
.d25-pre{white-space:pre-wrap}
.d25-actions{display:flex;gap:10px;flex-wrap:wrap}
.d25-total{text-align:right;font-size:1.05rem}
.d25-statut{display:inline-block;border-radius:12px;padding:2px 10px;font-size:.8rem;border:1px solid #c5ccd3;background:#f1f4f7}
.d25-statut-envoye{background:#e6f0fb;border-color:#b6d0ef}.d25-statut-accepte{background:#e8f5ec;border-color:#b9dcc4}
.d25-statut-refuse,.d25-statut-annule{background:#fdecec;border-color:#f0bcbc}.d25-statut-expire{background:#fff4e0;border-color:#f1d49a}
```

### FILE: apply_edits_025.php | MODE: create
```php
<?php
declare(strict_types=1);
/**
 * Modifications ciblées de fichiers existants pour la livraison 025.
 * - Validation de TOUTES les ancres avant la moindre écriture (tout ou rien).
 * - Idempotent : une modification déjà présente est ignorée.
 * - Compatible LF, CRLF et fins de ligne mélangées dans un même fichier. Sauvegarde dans .fortitude_backups/edits025_<horodatage>/.
 * À lancer après « php apply_patch.php ».
 */
// Nowdoc : aucun traitement des variables Blade ($opportunite) par PHP.
$panneauOpportunite = <<<'BLADE'
<section class="detail-panel"><h2>Devis commerciaux</h2>
<p>@if(\App\Support\AccesDevis025::ecrire(auth()->user()))<a href="{{ route('commercial.devis.create', ['opportunite' => $opportunite->id]) }}">Créer un devis pour cette opportunité</a> · @endif<a href="{{ route('commercial.devis.index', ['opportunite_id' => $opportunite->id, 'annee' => '']) }}">Voir les devis de cette opportunité</a></p></section>
@endsection
BLADE;

$edits = [
    // Fiche opportunité : accès direct à la création et à la liste des devis de l'affaire.
    ['resources/views/commercial/opportunite.blade.php', 'commercial.devis.create', '@endsection', $panneauOpportunite],
];

$racine = __DIR__;
$plan = [];
$erreurs = [];
foreach (array_map(static fn (array $e): array => $e + [4 => false], $edits) as [$rel, $marqueur, $cherche, $remplace, $optionnel]) {
    $chemin = $racine.'/'.$rel;
    if (! is_file($chemin)) {
        if ($optionnel) { echo "Ignoré (fichier absent) : $rel\n"; continue; }
        $erreurs[] = "Fichier introuvable : $rel"; continue;
    }
    $contenu = $plan[$rel]['contenu'] ?? (string) file_get_contents($chemin);
    $plan[$rel]['origine'] ??= (string) file_get_contents($chemin);
    if (str_contains($contenu, $marqueur)) {
        echo "Déjà appliqué : $rel (".substr($marqueur, 0, 40).")\n";
        $plan[$rel]['contenu'] = $contenu;
        continue;
    }
    // Ancre tolérante aux fins de ligne mélangées (LF et CRLF dans un même fichier).
    $motif = '/'.implode('\r?\n', array_map(static fn (string $l): string => preg_quote($l, '/'), explode("\n", $cherche))).'/';
    $nb = preg_match_all($motif, $contenu, $trouve, PREG_OFFSET_CAPTURE);
    if ($nb !== 1) { $erreurs[] = "Ancre introuvable ou ambiguë ($nb occurrence(s)) dans $rel : ".substr($cherche, 0, 60); continue; }
    [$texte, $debut] = $trouve[0][0];
    $fin = $debut + strlen($texte);
    $eol = (str_contains($texte, "\r\n") || substr($contenu, $fin, 2) === "\r\n") ? "\r\n" : "\n";
    $nouveau = str_replace("\n", $eol, str_replace("\r\n", "\n", $remplace));
    $plan[$rel]['contenu'] = substr($contenu, 0, $debut).$nouveau.substr($contenu, $fin);
    echo "À modifier : $rel\n";
}
if ($erreurs !== []) {
    fwrite(STDERR, "ABANDON, aucun fichier modifié :\n- ".implode("\n- ", $erreurs)."\n");
    exit(1);
}
$dir = $racine.'/.fortitude_backups/edits025_'.date('Ymd_His');
$ecrits = 0;
foreach ($plan as $rel => $p) {
    if (($p['contenu'] ?? $p['origine']) === $p['origine']) { continue; }
    $dest = $dir.'/'.$rel;
    if (! is_dir(dirname($dest)) && ! mkdir(dirname($dest), 0775, true) && ! is_dir(dirname($dest))) { fwrite(STDERR, "Sauvegarde impossible : $rel\n"); exit(1); }
    copy($racine.'/'.$rel, $dest);
    file_put_contents($racine.'/'.$rel, $p['contenu']);
    $ecrits++;
}
echo $ecrits === 0 ? "Rien à faire : toutes les modifications sont déjà en place.\n" : "$ecrits fichier(s) modifié(s). Sauvegarde : $dir\n";
```

### FILE: apply_nav_025.php | MODE: create
```php
<?php
declare(strict_types=1);
// Ajoute au menu : « Devis commerciaux » (Gestion commerciale) et « Pipeline groupe » (Holding). Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
$aDevis = str_contains($contenu, 'commercial.devis.index');
$aPipeline = str_contains($contenu, 'pipeline025.index');
if ($aDevis && $aPipeline) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
// Ancre du lien Pipeline : fin du bloc Mandats (024), sinon Refacturation (023), sinon Gouvernance groupe (017).
$ancrePipeline = str_contains($contenu, "route('mandats024.index')") ? 'mandats024' : (str_contains($contenu, "route('refact023.index')") ? 'refact023' : 'groupe017');
$sortie = []; $devisAjoute = $aDevis; $pipelineAjoute = $aPipeline; $dansBloc = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    if (! $aPipeline && str_contains($ligne, "routeIs('holding.*'") && ! str_contains($ligne, "'pipeline025.*'")) {
        $ligne = preg_replace("/'(mandats024|refact023|direction021l\.groupe)(\.\*)?'\)/", "'$1$2', 'pipeline025.*')", $ligne, 1) ?? $ligne;
    }
    $sortie[] = $ligne.$sep;
    if (! $devisAjoute && str_contains($ligne, "route('performance021k.index')")) {
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'commercial')) <a href=\"{{ route('commercial.devis.index') }}\" @if(request()->routeIs('commercial.devis.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Devis commerciaux</span></a> @endif".$sepIns;
        $devisAjoute = true;
    }
    if (! $pipelineAjoute) {
        if ($ancrePipeline === 'groupe017') { $fin = str_contains($ligne, "route('groupe017.index')"); }
        else {
            if (str_contains($ligne, "route('".$ancrePipeline.".index')")) { $dansBloc = true; }
            $fin = $dansBloc && trim($ligne) === '@endif';
        }
        if ($fin) {
            $sortie[] = "            @if(\\App\\Support\\AccesDevis025::consulterGroupe(auth()->user()))".$sepIns;
            $sortie[] = "                <a href=\"{{ route('pipeline025.index') }}\" @if(request()->routeIs('pipeline025.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Pipeline commercial groupe</span></a>".$sepIns;
            $sortie[] = "            @endif".$sepIns;
            $pipelineAjoute = true;
        }
    }
}
if (! $devisAjoute || ! $pipelineAjoute) { fwrite(STDERR, "Ancre du menu introuvable : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav025_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
```

### FILE: tests/Unit/DevisCommerciaux025UnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Models\DevisCommercial025;
use App\Support\CalculDevis025 as C;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class DevisCommerciaux025UnitTest extends TestCase
{
    public function test_ligne_calcule_remise_et_tva_en_decimal_exact(): void
    {
        self::assertSame(['ht' => '270.00', 'tva' => '54.00'], C::ligne('3', '100.00', '10', '0.2000'));
        self::assertSame(['ht' => '99.99', 'tva' => '20.00'], C::ligne('3', '33.33', '0', '0.2000'));
        self::assertSame(['ht' => '0.00', 'tva' => '0.00'], C::ligne('5', '40.00', '100', '0.2000'), 'remise de 100 %');
        self::assertSame(['ht' => '12.50', 'tva' => '0.00'], C::ligne('0.50', '25.00', '0', '0'), 'quantité décimale, sans TVA');
    }

    public function test_arrondis_au_demi_superieur_au_centime(): void
    {
        self::assertSame('0.03', C::ligne('1', '0.05', '50', '0')['ht'], '0,025 → 0,03');
        self::assertSame('66.66', C::ligne('3', '33.33', '33.33', '0')['ht']);
        self::assertSame('0.02', C::ligne('1', '0.03', '0', '0.5000')['tva'], '0,015 → 0,02');
        self::assertSame('0.01', C::ligne('1', '0.07', '0', '0.2000')['tva'], '0,014 → 0,01');
    }

    public function test_totaux_somment_les_lignes_arrondies(): void
    {
        $t = C::totaux([['ht' => '180000.00', 'tva' => '36000.00'], ['ht' => '30000.00', 'tva' => '6000.00']]);
        self::assertSame(['ht' => '210000.00', 'tva' => '42000.00', 'ttc' => '252000.00'], $t);
        self::assertSame(['ht' => '0.00', 'tva' => '0.00', 'ttc' => '0.00'], C::totaux([]));
        $cumul = C::totaux(array_fill(0, 3, ['ht' => '0.10', 'tva' => '0.02']));
        self::assertSame('0.30', $cumul['ht'], 'pas de dérive de flottant');
    }

    public function test_montant_par_periode_ramene_chaque_ligne_recurrente_a_la_periode_du_contrat(): void
    {
        $l = [
            ['frequence' => 'mensuel', 'total_ht' => '30000.00'],
            ['frequence' => 'annuel', 'total_ht' => '120000.00'],
            ['frequence' => 'ponctuel', 'total_ht' => '50000.00'],
        ];
        self::assertSame('40000.00', C::montantParPeriode($l, 'mensuel'));
        self::assertSame('120000.00', C::montantParPeriode($l, 'trimestriel'));
        self::assertSame('240000.00', C::montantParPeriode($l, 'semestriel'));
        self::assertSame('480000.00', C::montantParPeriode($l, 'annuel'));
        self::assertSame('8.33', C::montantParPeriode([['frequence' => 'annuel', 'total_ht' => '100.00']], 'mensuel'));
        self::assertSame('25.00', C::montantParPeriode([['frequence' => 'annuel', 'total_ht' => '100.00']], 'trimestriel'));
        self::assertSame('0.00', C::montantParPeriode([['frequence' => 'ponctuel', 'total_ht' => '10.00']], 'mensuel'));
    }

    public function test_periodicite_inconnue_est_refusee(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        C::montantParPeriode([], 'hebdomadaire');
    }

    public function test_ponctuel_recurrent_et_periodicite_suggeree(): void
    {
        $l = [['frequence' => 'mensuel', 'total_ht' => '10.00'], ['frequence' => 'mensuel', 'total_ht' => '5.00'],
            ['frequence' => 'annuel', 'total_ht' => '100.00'], ['frequence' => 'ponctuel', 'total_ht' => '7.50']];
        self::assertSame('7.50', C::totalPonctuel($l));
        self::assertTrue(C::aRecurrent($l));
        self::assertSame('mensuel', C::periodiciteSuggeree($l));
        $seul = [['frequence' => 'ponctuel', 'total_ht' => '1.00']];
        self::assertFalse(C::aRecurrent($seul));
        self::assertSame('mensuel', C::periodiciteSuggeree($seul));
        self::assertSame('annuel', C::periodiciteSuggeree([['frequence' => 'annuel', 'total_ht' => '1.00']]));
    }

    public function test_statut_effectif_deduit_lexpiration_sans_ecriture(): void
    {
        $d = new DevisCommercial025();
        $d->statut = 'envoye';
        $d->date_validite = '2026-11-02';
        self::assertSame('expire', $d->statutEffectif('2026-11-03'));
        self::assertSame('envoye', $d->statutEffectif('2026-11-02'), 'valable jusqu’au dernier jour inclus');
        self::assertSame('envoye', $d->statutEffectif('2026-10-01'));
        foreach (['brouillon', 'accepte', 'refuse', 'annule'] as $s) {
            $d->statut = $s;
            self::assertSame($s, $d->statutEffectif('2099-01-01'), $s);
        }
    }

    public function test_vues_compilent_et_nont_aucune_sortie_non_echappee(): void
    {
        $dossier = dirname(__DIR__, 2).'/resources/views/devis025';
        $fichiers = glob($dossier.'/*.blade.php');
        self::assertCount(6, $fichiers);
        foreach ($fichiers as $f) {
            $source = (string) file_get_contents($f);
            self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE), basename($f));
            self::assertStringNotContainsString('{!!', $source, basename($f));
        }
    }

    public function test_scripts_de_livraison_sont_idempotents_et_sauvegardent(): void
    {
        $racine = dirname(__DIR__, 2);
        $nav = (string) file_get_contents($racine.'/apply_nav_025.php');
        self::assertStringContainsString("str_contains(\$contenu, 'commercial.devis.index')", $nav);
        self::assertStringContainsString('.fortitude_backups', $nav);
        $edits = (string) file_get_contents($racine.'/apply_edits_025.php');
        self::assertStringContainsString('Déjà appliqué', $edits);
        self::assertStringContainsString('aucun fichier modifié', $edits);
    }
}
```

### FILE: tests/Feature/DevisCommerciaux025FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Models\Client;
use App\Models\ContratClient;
use App\Models\DevisCommercial025;
use App\Models\Opportunite;
use App\Models\User;
use App\Services\DevisCommerciaux025;
use App\Services\MandatsService024;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\CompteurSocietes024;
use Tests\TestCase;

final class DevisCommerciaux025FeatureTest extends TestCase
{
    private int $a;
    private int $b;
    private int $p;
    private User $admin;
    private User $direction;
    private User $commercial;
    private User $comptable;
    private User $lecteurGroupe;
    private User $sansAcces;
    private User $directionB;
    private User $commercialB;
    private DevisCommerciaux025 $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $config = DB::connection()->getConfig();
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS utilisateur');
        if (config('app.env') !== 'testing' || ($config['driver'] ?? '') !== 'mysql'
            || ($config['database'] ?? '') !== 'fortitude_test'
            || ($config['username'] ?? '') !== 'fortitude_test_user'
            || (int) ($config['port'] ?? 0) !== 3307
            || $reel->nom !== 'fortitude_test'
            || ! str_starts_with((string) $reel->utilisateur, 'fortitude_test_user@')) {
            throw new \LogicException('ARRÊT : la suite 025 exige fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'prospects', 'opportunites', 'clients', 'contrats_clients',
            'devis_commerciaux_025', 'lignes_devis_commerciaux_025', 'catalogue_references_021', 'commerciaux'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        DB::beginTransaction();
        $ids = [];
        for ($i = 254; $i >= 201 && count($ids) < 3; $i--) {
            if (! DB::table('societes')->where('id', $i)->exists()) {
                DB::table('societes')->insert(['id' => $i, 'code' => 'T025'.$i, 'nom' => 'Société de test 025 '.$i, 'actif' => 1]);
                $ids[] = $i;
            }
        }
        if (count($ids) !== 3) {
            throw new \LogicException('Trois identifiants temporaires sont nécessaires pour 025.');
        }
        [$this->a, $this->b, $this->p] = $ids;
        $this->admin = $this->utilisateur('complet');
        $this->lecteurGroupe = $this->utilisateur('lecture');
        $this->sansAcces = $this->utilisateur('aucun');
        $this->direction = $this->membre('direction', $this->a);
        $this->commercial = $this->membre('commercial', $this->a);
        $this->comptable = $this->membre('comptable', $this->a);
        $this->directionB = $this->membre('direction', $this->b);
        $this->commercialB = $this->membre('commercial', $this->b);
        $this->svc = app(DevisCommerciaux025::class);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        CompteurSocietes024::restaurer();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- fixtures

    private function utilisateur(string $groupe = 'aucun', ?int $appartenance = null): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Compte de test 025', 'email' => 'test025'.bin2hex(random_bytes(7)).'@example.invalid',
            'password_hash' => password_hash('CompteDeTest025!', PASSWORD_BCRYPT, ['cost' => 4]),
            'acces_groupe' => $groupe, 'actif' => 1, 'societe_appartenance_id' => $appartenance,
        ]);
        $u = new User();
        $u->id = (int) $id;
        $u->actif = 1;
        $u->acces_groupe = $groupe;
        return $u;
    }

    private function membre(string $role, int $societe, ?int $appartenance = null): User
    {
        $u = $this->utilisateur('aucun', $appartenance);
        DB::table('user_societes')->insert(['user_id' => $u->id, 'societe_id' => $societe, 'role' => $role]);
        return $u;
    }

    private function connecter(User $u, int $societe): void
    {
        $this->actingAs($u);
        session()->put('societe_active_id', $societe);
    }

    private function client(int $societe, string $code = 'CLI1', string $nom = 'Client de test'): int
    {
        return (int) DB::table('clients')->insertGetId(['societe_id' => $societe, 'code' => $code, 'nom' => $nom]);
    }

    private function prospect(int $societe, string $nom = 'Prospect de test', ?int $clientId = null): int
    {
        return (int) DB::table('prospects')->insertGetId(['societe_id' => $societe, 'nom' => $nom,
            'telephone' => '0340000000', 'email' => 'p@example.invalid', 'client_id' => $clientId]);
    }

    private function opportunite(int $societe, int $prospect, string $etape = 'qualification', string $titre = 'Affaire de test'): int
    {
        return (int) DB::table('opportunites')->insertGetId(['societe_id' => $societe, 'prospect_id' => $prospect,
            'titre' => $titre, 'etape' => $etape]);
    }

    private function donnees(array $sur = []): array
    {
        return $sur + ['objet' => 'Télésurveillance du site principal', 'prospect_id' => null, 'client_id' => null,
            'date_devis' => now()->toDateString(), 'date_validite' => now()->addDays(30)->toDateString(),
            'conditions' => 'Paiement à 30 jours.'];
    }

    private function ligne(string $designation, string $frequence, string $qte, string $prix, string $remise = '0', string $tva = '0.2000'): array
    {
        return ['designation' => $designation, 'frequence' => $frequence, 'quantite' => $qte,
            'prix_unitaire_ht' => $prix, 'remise_pourcent' => $remise, 'tva_taux' => $tva];
    }

    /** @return list<array<string, mixed>> */
    private function lignesStandard(): array
    {
        return [$this->ligne('Installation', 'ponctuel', '2', '100000.00', '10'), $this->ligne('Télésurveillance', 'mensuel', '1', '30000.00')];
    }

    private function lignesRecurrentes(): array
    {
        return [$this->ligne('Installation', 'ponctuel', '1', '50000.00'), $this->ligne('Télésurveillance', 'mensuel', '1', '30000.00'),
            $this->ligne('Maintenance annuelle', 'annuel', '1', '120000.00')];
    }

    /** Devis créé par l'acteur courant, déjà envoyé et accepté. */
    private function devisAccepte(User $acteur, int $societe, array $donnees, array $lignes): DevisCommercial025
    {
        $this->connecter($acteur, $societe);
        $d = $this->svc->creer($acteur, $donnees, $lignes);
        $this->svc->envoyer($acteur, (int) $d->id);
        $this->svc->accepter($acteur, (int) $d->id, ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto']);
        return DevisCommercial025::query()->findOrFail($d->id);
    }

    private function refus(callable $action, string $cle, string $contexte = ''): void
    {
        try {
            $action();
            self::fail('Refus attendu : '.$contexte);
        } catch (ValidationException $e) {
            self::assertArrayHasKey($cle, $e->errors(), $contexte.' — erreurs : '.json_encode(array_keys($e->errors())));
        }
    }

    private function http(User $u, int $societe): static
    {
        return $this->actingAs($u)->withSession(['societe_active_id' => $societe, 'fortitude_mfa_user_id' => $u->id]);
    }

    // ---------------------------------------------------------------- création

    public function test_creation_numerotation_et_totaux_exacts(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d1 = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $annee = (int) date('Y');
        self::assertSame(sprintf('DEV-%d-0001', $annee), $d1->numero);
        self::assertSame('210000.00', $d1->fresh()->total_ht);
        self::assertSame('42000.00', $d1->fresh()->total_tva);
        self::assertSame('252000.00', $d1->fresh()->total_ttc);
        self::assertSame('brouillon', $d1->fresh()->statut);
        $lignes = $this->svc->lignes((int) $d1->id);
        self::assertSame([1, 2], array_map(static fn ($l) => (int) $l['ordre'], $lignes));
        self::assertSame(['180000.00', '30000.00'], array_map(static fn ($l) => $l['total_ht'], $lignes));
        self::assertSame(1, DB::table('audit_log')->where('societe_id', $this->a)->where('table_name', 'devis_commerciaux_025')
            ->where('row_id', $d1->id)->where('action', 'create')->count());

        $d2 = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        self::assertSame(sprintf('DEV-%d-0002', $annee), $d2->numero);
        $futur = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect, 'date_devis' => '2099-01-10', 'date_validite' => '2099-02-10']), $this->lignesStandard());
        self::assertSame('DEV-2099-0001', $futur->numero, 'séquence propre à chaque année');

        $prospectB = $this->prospect($this->b);
        $this->connecter($this->commercialB, $this->b);
        $dB = $this->svc->creer($this->commercialB, $this->donnees(['prospect_id' => $prospectB]), $this->lignesStandard());
        self::assertSame(sprintf('DEV-%d-0001', $annee), $dB->numero, 'séquence propre à chaque société');
    }

    public function test_validations_de_creation(): void
    {
        $prospect = $this->prospect($this->a);
        $prospectB = $this->prospect($this->b, 'Prospect de B');
        $clientB = $this->client($this->b, 'CLB1', 'Client de B');
        DB::table('catalogue_references_021')->insert(['societe_id' => $this->b, 'code' => 'REF-B', 'nom' => 'Réf B', 'nature' => 'service',
            'frequence' => 'mensuel', 'unite' => 'mois', 'prix_ht' => '1.00', 'tva_taux' => '0.2000', 'actif' => 1, 'created_by' => $this->admin->id]);
        $refB = (int) DB::table('catalogue_references_021')->where('code', 'REF-B')->value('id');
        DB::table('commerciaux')->insert(['societe_id' => $this->a, 'nom' => 'Inactif', 'actif' => 0]);
        $commercialInactif = (int) DB::table('commerciaux')->where('nom', 'Inactif')->value('id');
        $this->connecter($this->commercial, $this->a);
        $ok = $this->donnees(['prospect_id' => $prospect]);
        $l = $this->lignesStandard();
        $creer = fn (array $d, array $lignes) => fn () => $this->svc->creer($this->commercial, $d, $lignes);

        $this->refus($creer($this->donnees(), $l), 'client_id', 'aucun destinataire');
        $this->refus($creer($this->donnees(['prospect_id' => $prospectB]), $l), 'prospect_id', 'prospect d’une autre société');
        $this->refus($creer($this->donnees(['prospect_id' => $prospect, 'client_id' => $clientB]), $l), 'client_id', 'client d’une autre société');
        $this->refus($creer($ok + ['commercial_id' => $commercialInactif], $l), 'commercial_id', 'commercial inactif');
        $this->refus($creer(array_merge($ok, ['objet' => ' ']), $l), 'objet', 'objet vide');
        $this->refus($creer(array_merge($ok, ['date_devis' => '2026-02-31']), $l), 'date_devis', 'date invalide');
        $this->refus($creer(array_merge($ok, ['date_validite' => now()->subDay()->toDateString()]), $l), 'date_validite', 'validité avant le devis');
        $this->refus($creer($ok, []), 'lignes', 'aucune ligne');
        $this->refus($creer($ok, array_fill(0, 51, $l[0])), 'lignes', 'plus de 50 lignes');
        $this->refus($creer($ok, [array_merge($l[0], ['frequence' => 'hebdomadaire'])]), 'lignes.0.frequence', 'fréquence');
        $this->refus($creer($ok, [array_merge($l[0], ['quantite' => '0'])]), 'lignes.0.quantite', 'quantité nulle');
        $this->refus($creer($ok, [array_merge($l[0], ['prix_unitaire_ht' => '-1.00'])]), 'lignes.0.prix_unitaire_ht', 'prix négatif');
        $this->refus($creer($ok, [array_merge($l[0], ['remise_pourcent' => '100.01'])]), 'lignes.0.remise_pourcent', 'remise > 100');
        $this->refus($creer($ok, [array_merge($l[0], ['tva_taux' => '1.5000'])]), 'lignes.0.tva_pourcent', 'TVA > 100 %');
        $this->refus($creer($ok, [array_merge($l[0], ['designation' => ''])]), 'lignes.0.designation', 'désignation vide');
        $this->refus($creer($ok, [array_merge($l[0], ['catalogue_reference_id' => $refB])]), 'lignes.0.catalogue_reference_id', 'catalogue d’une autre société');
        $this->refus($creer($ok, [array_merge($l[0], ['prix_unitaire_ht' => '10.005'])]), 'lignes.0.quantite', 'trois décimales');
        self::assertSame(0, DevisCommercial025::query()->count(), 'aucun devis créé par les cas refusés');
        self::assertSame(0, DB::table('lignes_devis_commerciaux_025')->where('societe_id', $this->a)->count());
    }

    public function test_modification_uniquement_en_brouillon_et_totaux_recalcules(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->svc->modifier($this->commercial, (int) $d->id, $this->donnees(['prospect_id' => $prospect, 'objet' => 'Objet révisé']),
            [$this->ligne('Prestation unique', 'ponctuel', '1', '1000.00', '0', '0')]);
        $d->refresh();
        self::assertSame('Objet révisé', $d->objet);
        self::assertSame(['1000.00', '0.00', '1000.00'], [$d->total_ht, $d->total_tva, $d->total_ttc]);
        self::assertCount(1, $this->svc->lignes((int) $d->id));
        $this->svc->envoyer($this->commercial, (int) $d->id);
        $this->refus(fn () => $this->svc->modifier($this->commercial, (int) $d->id, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard()), 'devis', 'modification après envoi');
    }

    // ---------------------------------------------------------------- transitions

    public function test_envoi_regles_et_avancement_de_lopportunite(): void
    {
        $prospect = $this->prospect($this->a);
        $opp = $this->opportunite($this->a, $prospect, 'qualification');
        $oppAvancee = $this->opportunite($this->a, $prospect, 'negociation', 'Déjà en négociation');
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['opportunite_id' => $opp]), $this->lignesStandard());
        self::assertSame($prospect, (int) $d->prospect_id, 'le prospect vient de l’opportunité');
        $this->svc->envoyer($this->commercial, (int) $d->id);
        $d->refresh();
        self::assertSame(['envoye', now()->toDateString()], [$d->statut, $d->date_envoi]);
        self::assertSame('proposition', DB::table('opportunites')->where('id', $opp)->value('etape'));
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'opportunites')->where('row_id', $opp)->where('action', 'update')->count());
        $this->refus(fn () => $this->svc->envoyer($this->commercial, (int) $d->id), 'devis', 'double envoi');

        $d2 = $this->svc->creer($this->commercial, $this->donnees(['opportunite_id' => $oppAvancee]), $this->lignesStandard());
        $this->svc->envoyer($this->commercial, (int) $d2->id);
        self::assertSame('negociation', DB::table('opportunites')->where('id', $oppAvancee)->value('etape'), 'jamais de retour en arrière');

        $zero = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), [$this->ligne('Offert', 'ponctuel', '1', '0.00')]);
        $this->refus(fn () => $this->svc->envoyer($this->commercial, (int) $zero->id), 'devis', 'total nul');
        $perime = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect,
            'date_devis' => now()->subDays(10)->toDateString(), 'date_validite' => now()->subDay()->toDateString()]), $this->lignesStandard());
        $this->refus(fn () => $this->svc->envoyer($this->commercial, (int) $perime->id), 'devis', 'validité dépassée');
    }

    public function test_acceptation_regles_de_date_et_effet_sur_lopportunite(): void
    {
        $prospect = $this->prospect($this->a);
        $opp = $this->opportunite($this->a, $prospect);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['opportunite_id' => $opp]), $this->lignesStandard());
        $accepter = fn (array $x) => fn () => $this->svc->accepter($this->commercial, (int) $d->id, $x + ['signataire_client' => 'M. Rakoto', 'date_decision' => now()->toDateString()]);
        $this->refus($accepter([]), 'devis', 'acceptation d’un brouillon');
        $this->svc->envoyer($this->commercial, (int) $d->id);
        $this->refus($accepter(['signataire_client' => '']), 'signataire_client', 'signataire manquant');
        $this->refus($accepter(['date_decision' => now()->addDay()->toDateString()]), 'date_decision', 'date future');
        $this->refus($accepter(['date_decision' => '2026-13-01']), 'date_decision', 'date invalide');
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update(['date_envoi' => now()->subDays(2)->toDateString()]);
        $this->refus($accepter(['date_decision' => now()->subDays(3)->toDateString()]), 'date_decision', 'avant l’envoi');
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update(['date_validite' => now()->subDay()->toDateString(), 'date_devis' => now()->subDays(5)->toDateString()]);
        $this->refus($accepter([]), 'date_decision', 'validité dépassée à la date d’acceptation');
        $this->svc->accepter($this->commercial, (int) $d->id, ['date_decision' => now()->subDay()->toDateString(),
            'signataire_client' => 'M. Rakoto', 'reference_bon_commande' => 'BC-77']);
        $d->refresh();
        self::assertSame(['accepte', 'M. Rakoto', 'BC-77'], [$d->statut, $d->signataire_client, $d->reference_bon_commande]);
        $o = DB::table('opportunites')->where('id', $opp)->first();
        self::assertSame(['gagne', 100], [$o->etape, (int) $o->probabilite]);
        self::assertSame('210000.00', $o->montant_estime_ht);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'devis_commerciaux_025')->where('row_id', $d->id)->where('action', 'update')->count() - 1);
    }

    public function test_refus_et_perte_de_lopportunite_sans_jamais_deprecier_une_affaire_gagnee(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $envoye = function (?int $opp) {
            $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $opp === null ? $this->prospect($this->a, 'P'.bin2hex(random_bytes(3))) : null, 'opportunite_id' => $opp]), $this->lignesStandard());
            $this->svc->envoyer($this->commercial, (int) $d->id);
            return (int) $d->id;
        };
        $o1 = $this->opportunite($this->a, $prospect, 'qualification', 'O1');
        $id1 = $envoye($o1);
        $this->refus(fn () => $this->svc->refuser($this->commercial, $id1, 'non', false), 'motif', 'motif trop court');
        $this->svc->refuser($this->commercial, $id1, 'Prix trop élevé', false);
        $d1 = DevisCommercial025::query()->find($id1);
        self::assertSame(['refuse', 'Prix trop élevé'], [$d1->statut, $d1->motif_decision]);
        self::assertSame('proposition', DB::table('opportunites')->where('id', $o1)->value('etape'), 'sans demande, l’opportunité reste ouverte');

        $o2 = $this->opportunite($this->a, $prospect, 'qualification', 'O2');
        $this->svc->refuser($this->commercial, $envoye($o2), 'Choix d’un concurrent', true);
        $o2l = DB::table('opportunites')->where('id', $o2)->first();
        self::assertSame(['perdu', 0], [$o2l->etape, (int) $o2l->probabilite]);

        $o3 = $this->opportunite($this->a, $prospect, 'gagne', 'O3');
        $this->svc->refuser($this->commercial, $envoye($o3), 'Doublon de devis', true);
        self::assertSame('gagne', DB::table('opportunites')->where('id', $o3)->value('etape'), 'une affaire gagnée n’est jamais perdue automatiquement');

        $brouillon = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->refus(fn () => $this->svc->refuser($this->commercial, (int) $brouillon->id, 'Motif suffisant', false), 'devis', 'refus d’un brouillon');
    }

    public function test_annulation_brouillon_ou_envoye_mais_jamais_accepte(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $b = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->refus(fn () => $this->svc->annuler($this->commercial, (int) $b->id, 'abc'), 'motif', 'motif trop court');
        $this->svc->annuler($this->commercial, (int) $b->id, 'Demande abandonnée');
        self::assertSame('annule', $b->fresh()->statut);
        $this->refus(fn () => $this->svc->annuler($this->commercial, (int) $b->id, 'Deuxième tentative'), 'devis', 'double annulation');

        $e = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->svc->envoyer($this->commercial, (int) $e->id);
        $this->svc->annuler($this->commercial, (int) $e->id, 'Erreur sur le périmètre');
        self::assertSame('annule', $e->fresh()->statut);

        $a = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->refus(fn () => $this->svc->annuler($this->commercial, (int) $a->id, 'Trop tard pour annuler'), 'devis', 'annulation d’un devis accepté');
    }

    public function test_expiration_deduite_filtres_et_indicateurs(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->svc->envoyer($this->commercial, (int) $d->id);
        self::assertSame(1, $this->svc->requete(['statut' => 'envoye'])->count());
        self::assertSame(0, $this->svc->requete(['statut' => 'expire'])->count());
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update([
            'date_devis' => now()->subDays(40)->toDateString(), 'date_envoi' => now()->subDays(39)->toDateString(),
            'date_validite' => now()->subDays(9)->toDateString(), 'annee' => (int) now()->subDays(40)->format('Y')]);
        self::assertSame('expire', DevisCommercial025::query()->find($d->id)->statutEffectif());
        self::assertSame(1, $this->svc->requete(['statut' => 'expire'])->count());
        self::assertSame(0, $this->svc->requete(['statut' => 'envoye'])->count());
        $annee = (int) now()->subDays(40)->format('Y');
        $s = $this->svc->synthese($annee);
        self::assertSame([1, 0, 1], [$s['expires'], $s['en_cours'], $s['envoyes']]);
        self::assertSame('0.0', $s['taux']);
        $this->refus(fn () => $this->svc->accepter($this->commercial, (int) $d->id, ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto']), 'date_decision', 'acceptation d’un devis expiré');
        $this->svc->refuser($this->commercial, (int) $d->id, 'Réponse tardive négative', false);
        self::assertSame('refuse', $d->fresh()->statut, 'un refus tardif reste enregistrable');
    }

    public function test_revision_copie_les_lignes_et_garde_la_filiation(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect, 'conditions' => 'Conditions d’origine']), $this->lignesStandard());
        $this->svc->envoyer($this->commercial, (int) $d->id);
        $this->svc->refuser($this->commercial, (int) $d->id, 'Remise demandée', false);
        $r = $this->svc->dupliquer($this->commercial, (int) $d->id);
        self::assertNotSame($d->numero, $r->numero);
        self::assertSame(['brouillon', 2, (int) $d->id], [$r->statut, (int) $r->revision, (int) $r->devis_parent_id]);
        self::assertSame(['210000.00', null, now()->toDateString(), now()->addDays(30)->toDateString(), 'Conditions d’origine'],
            [$r->total_ht, $r->contrat_id, $r->date_devis, $r->date_validite, $r->conditions]);
        self::assertSame(array_column($this->svc->lignes((int) $d->id), 'designation'), array_column($this->svc->lignes((int) $r->id), 'designation'));
        $r3 = $this->svc->dupliquer($this->commercial, (int) $r->id);
        self::assertSame(3, (int) $r3->revision);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'devis_commerciaux_025')->where('row_id', $r->id)->where('action', 'create')->count());
    }

    // ---------------------------------------------------------------- conversion en contrat

    public function test_conversion_cree_le_contrat_avec_le_montant_recurrent_exact(): void
    {
        $client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
        $prospect = $this->prospect($this->a, 'Hôtel Soleil', $client);
        $opp = $this->opportunite($this->a, $prospect);
        $d = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['opportunite_id' => $opp]), $this->lignesRecurrentes());
        self::assertSame($client, (int) $d->client_id, 'le client vient du prospect');

        $contrat = $this->svc->convertir($this->commercial, (int) $d->id, ['periodicite' => 'trimestriel',
            'date_debut' => now()->toDateString(), 'reference' => 'CTR-TEST-1']);
        $c = ContratClient::query()->findOrFail($contrat->id);
        self::assertSame(['brouillon', 'trimestriel', '120000.00', 'CTR-TEST-1', $client, $opp],
            [$c->statut, $c->periodicite, $c->montant_ht_previsionnel, $c->reference, (int) $c->client_id, (int) $c->opportunite_id]);
        self::assertStringContainsString($d->numero, (string) $c->notes);
        self::assertStringContainsString('50000.00', (string) $c->notes, 'les lignes ponctuelles sont rappelées');
        self::assertSame((int) $c->id, (int) $d->fresh()->contrat_id);
        self::assertSame('gagne', DB::table('opportunites')->where('id', $opp)->value('etape'));
        $this->refus(fn () => $this->svc->convertir($this->commercial, (int) $d->id, ['date_debut' => now()->toDateString()]), 'devis', 'double conversion');
        self::assertSame(1, ContratClient::query()->count());

        $d2 = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), [$this->ligne('Abonnement', 'mensuel', '1', '10000.00')]);
        $c2 = $this->svc->convertir($this->commercial, (int) $d2->id, ['date_debut' => now()->toDateString()]);
        self::assertSame('CTR-'.substr((string) $d2->numero, 4), $c2->reference, 'référence par défaut');
        self::assertSame(['mensuel', '10000.00'], [$c2->periodicite, $c2->montant_ht_previsionnel]);
    }

    public function test_conversion_refusee_dans_les_cas_incoherents(): void
    {
        $client = $this->client($this->a, 'CLI1');
        $clientB = $this->client($this->b, 'CLB1');
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $envoye = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $client]), $this->lignesRecurrentes());
        $this->refus(fn () => $this->svc->convertir($this->commercial, (int) $envoye->id, ['date_debut' => now()->toDateString()]), 'devis', 'devis non accepté');
        $this->svc->envoyer($this->commercial, (int) $envoye->id);
        $this->refus(fn () => $this->svc->convertir($this->commercial, (int) $envoye->id, ['date_debut' => now()->toDateString()]), 'devis', 'devis seulement envoyé');

        $ponctuel = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), [$this->ligne('Matériel', 'ponctuel', '1', '10000.00')]);
        $this->refus(fn () => $this->svc->convertir($this->commercial, (int) $ponctuel->id, ['date_debut' => now()->toDateString()]), 'devis', 'aucune ligne récurrente');

        $d = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospect]), $this->lignesRecurrentes());
        $conv = fn (array $o) => fn () => $this->svc->convertir($this->commercial, (int) $d->id, $o + ['date_debut' => now()->toDateString()]);
        $this->refus($conv(['periodicite' => 'hebdomadaire', 'client_id' => $client]), 'periodicite', 'périodicité inconnue');
        $this->refus($conv(['date_fin' => now()->subDay()->toDateString(), 'client_id' => $client]), 'date_fin', 'fin avant début');
        $this->refus($conv([]), 'client_id', 'aucun client ni création');
        $this->refus($conv(['client_id' => $clientB]), 'client_id', 'client d’une autre société');
        $this->refus($conv(['client_id' => $client, 'reference' => str_repeat('X', 61)]), 'reference', 'référence trop longue');
        $this->svc->convertir($this->commercial, (int) $d->id, ['date_debut' => now()->toDateString(), 'client_id' => $client, 'reference' => 'CTR-DOUBLON']);
        $d2 = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), $this->lignesRecurrentes());
        $this->refus(fn () => $this->svc->convertir($this->commercial, (int) $d2->id, ['date_debut' => now()->toDateString(), 'reference' => 'CTR-DOUBLON']), 'reference', 'référence déjà utilisée');
        self::assertNull($d2->fresh()->contrat_id, 'aucun effet partiel après un refus');
    }

    public function test_creation_du_client_a_la_conversion_est_reservee_a_la_direction(): void
    {
        $this->client($this->a, 'CLI1');
        $prospect = $this->prospect($this->a, 'Nouveau client SARL');
        $d = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospect]), $this->lignesRecurrentes());
        try {
            $this->svc->convertir($this->commercial, (int) $d->id, ['date_debut' => now()->toDateString(), 'creer_client' => true, 'client_code' => 'NVX1']);
            self::fail('403 attendu : seule la direction crée un client');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertSame(0, Client::query()->where('code', 'NVX1')->count());
        self::assertNull($d->fresh()->contrat_id);

        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->svc->convertir($this->direction, (int) $d->id, ['date_debut' => now()->toDateString(), 'creer_client' => true, 'client_code' => 'CLI1']), 'client_code', 'code client déjà pris');
        $this->refus(fn () => $this->svc->convertir($this->direction, (int) $d->id, ['date_debut' => now()->toDateString(), 'creer_client' => true, 'client_code' => '']), 'client_code', 'code client vide');
        $contrat = $this->svc->convertir($this->direction, (int) $d->id, ['date_debut' => now()->toDateString(), 'creer_client' => true, 'client_code' => 'NVX1']);
        $nouveau = Client::query()->where('code', 'NVX1')->firstOrFail();
        self::assertSame(['Nouveau client SARL', $nouveau->id], [$nouveau->nom, (int) $contrat->client_id]);
        self::assertSame((int) $nouveau->id, (int) DB::table('prospects')->where('id', $prospect)->value('client_id'));
        self::assertSame($this->a, (int) $nouveau->societe_id);
    }

    // ---------------------------------------------------------------- droits, isolation, mandats

    public function test_seuls_direction_commercial_et_groupe_complet_ecrivent(): void
    {
        $prospect = $this->prospect($this->a);
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->svc->creer($interdit, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->sansAcces, $this->a);
        try {
            $this->svc->creer($this->sansAcces, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
            self::fail('accès refusé attendu');
        } catch (HttpException|AuthorizationException $e) {
            self::addToAssertionCount(1);
        }
        foreach ([$this->direction, $this->commercial, $this->admin] as $autorise) {
            $this->connecter($autorise, $this->a);
            self::assertSame('brouillon', $this->svc->creer($autorise, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard())->statut);
        }
        // Même un acteur autorisé ne peut agir qu'au nom de l'utilisateur authentifié.
        $this->connecter($this->commercial, $this->a);
        try {
            $this->svc->creer($this->direction, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
            self::fail('403 attendu');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    public function test_isolation_stricte_entre_societes(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $this->connecter($this->directionB, $this->b);
        self::assertNull(DevisCommercial025::query()->find($d->id));
        self::assertSame(0, $this->svc->requete([])->count());
        self::assertSame([], $this->svc->lignes((int) $d->id));
        self::assertSame(0, $this->svc->synthese((int) date('Y'))['nombre']);
        foreach (['envoyer' => fn () => $this->svc->envoyer($this->directionB, (int) $d->id),
            'annuler' => fn () => $this->svc->annuler($this->directionB, (int) $d->id, 'Tentative inter-société'),
            'dupliquer' => fn () => $this->svc->dupliquer($this->directionB, (int) $d->id),
            'convertir' => fn () => $this->svc->convertir($this->directionB, (int) $d->id, ['date_debut' => now()->toDateString()])] as $nom => $action) {
            try {
                $action();
                self::fail('404 attendu : '.$nom);
            } catch (ModelNotFoundException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('brouillon', DB::table('devis_commerciaux_025')->where('id', $d->id)->value('statut'));
    }

    public function test_collaborateur_prestataire_commercial_cree_mais_ne_convertit_pas(): void
    {
        $prospect = $this->prospect($this->a);
        $client = $this->client($this->a);
        $nexora = $this->membre('commercial', $this->p, $this->p);
        $aurion = $this->membre('comptable', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'commercial');
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'comptabilite');
        self::assertSame(['commercial'], DB::table('user_societes')->where('user_id', $nexora->id)->where('societe_id', $this->a)->pluck('role')->all());

        $d = $this->devisAccepte($nexora, $this->a, $this->donnees(['prospect_id' => $prospect, 'client_id' => $client]), $this->lignesRecurrentes());
        try {
            $this->svc->convertir($nexora, (int) $d->id, ['date_debut' => now()->toDateString()]);
            self::fail('403 attendu : le profil de service est en lecture seule sur les contrats');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertNull($d->fresh()->contrat_id);
        self::assertSame(0, ContratClient::query()->count());

        $this->http($nexora, $this->a)->get('/commercial/devis')->assertOk();
        $this->http($nexora, $this->a)->get('/commercial/devis/'.$d->id)->assertOk();
        $this->http($aurion, $this->a)->get('/commercial/devis')->assertForbidden();
        $this->http($aurion, $this->a)->get('/commercial/devis/'.$d->id)->assertForbidden();
    }

    // ---------------------------------------------------------------- HTTP de bout en bout

    public function test_cycle_complet_par_requetes_http(): void
    {
        $client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
        $prospect = $this->prospect($this->a, 'Hôtel Soleil', $client);
        $opp = $this->opportunite($this->a, $prospect, 'qualification', 'Surveillance hôtel');
        $lignes = [
            ['catalogue_reference_id' => '', 'designation' => 'Installation', 'frequence' => 'ponctuel', 'quantite' => '2', 'prix_unitaire_ht' => '100000.00', 'remise_pourcent' => '10', 'tva_pourcent' => '20'],
            ['catalogue_reference_id' => '', 'designation' => 'Télésurveillance', 'frequence' => 'mensuel', 'quantite' => '1', 'prix_unitaire_ht' => '30000', 'remise_pourcent' => '', 'tva_pourcent' => '20'],
            ['catalogue_reference_id' => '', 'designation' => '', 'frequence' => 'ponctuel', 'quantite' => '', 'prix_unitaire_ht' => '', 'remise_pourcent' => '', 'tva_pourcent' => ''],
        ];
        $corps = ['objet' => '<script>alert(1)</script>', 'opportunite_id' => $opp, 'date_devis' => now()->toDateString(),
            'date_validite' => now()->addDays(30)->toDateString(), 'conditions' => 'Paiement à 30 jours.', 'lignes' => $lignes];

        $this->http($this->commercial, $this->a)->get('/commercial/devis')->assertOk()->assertSee('Devis commerciaux');
        $this->http($this->commercial, $this->a)->get('/commercial/devis/nouveau?opportunite='.$opp)->assertOk()->assertSee('Surveillance hôtel');

        $mauvais = $corps;
        $mauvais['lignes'][0]['prix_unitaire_ht'] = '10.005';
        $this->http($this->commercial, $this->a)->post('/commercial/devis', $mauvais)->assertSessionHasErrors('lignes.0.prix_unitaire_ht');
        self::assertSame(0, DevisCommercial025::query()->count());

        $this->http($this->commercial, $this->a)->post('/commercial/devis', $corps)->assertRedirect();
        $d = DevisCommercial025::query()->firstOrFail();
        self::assertSame(['210000.00', 2], [$d->total_ht, count($this->svc->lignes((int) $d->id))], 'la ligne vide est ignorée, les totaux sont calculés côté serveur');
        $base = '/commercial/devis/'.$d->id;
        $page = $this->http($this->commercial, $this->a)->get($base)->assertOk();
        $page->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)->assertSee($d->numero);
        $this->http($this->commercial, $this->a)->get($base.'/modifier')->assertOk();
        $this->http($this->commercial, $this->a)->put($base, ['conditions' => 'Conditions révisées'] + $corps)->assertRedirect($base);
        self::assertSame('Conditions révisées', $d->fresh()->conditions);

        $this->http($this->commercial, $this->a)->post($base.'/envoyer')->assertRedirect($base);
        self::assertSame('envoye', $d->fresh()->statut);
        $this->http($this->commercial, $this->a)->get($base.'/modifier')->assertRedirect($base);
        $this->http($this->commercial, $this->a)->post($base.'/accepter', ['date_decision' => now()->toDateString(), 'signataire_client' => ''])->assertSessionHasErrors('signataire_client');
        self::assertSame('envoye', $d->fresh()->statut);
        $this->http($this->commercial, $this->a)->post($base.'/accepter', ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto'])->assertRedirect($base);
        self::assertSame('accepte', $d->fresh()->statut);
        $this->http($this->commercial, $this->a)->get($base)->assertSee('Convertir en contrat');

        $reponse = $this->http($this->commercial, $this->a)->post($base.'/convertir', ['periodicite' => 'mensuel', 'date_debut' => now()->toDateString()]);
        $contrat = ContratClient::query()->firstOrFail();
        $reponse->assertRedirect('/contrats/'.$contrat->id);
        self::assertSame(['30000.00', 'brouillon'], [$contrat->montant_ht_previsionnel, $contrat->statut]);

        $imprime = $this->http($this->commercial, $this->a)->get($base.'/imprimer')->assertOk();
        $imprime->assertSee('Bon pour accord', false)->assertSee('Accepté')->assertSee($d->numero)->assertSee('&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->http($this->commercial, $this->a)->get('/commercial/devis?q='.urlencode($d->numero))->assertOk()->assertSee($d->numero);
        $this->http($this->commercial, $this->a)->get('/commercial/opportunites/'.$opp)->assertOk()
            ->assertSee('commercial/devis/nouveau?opportunite='.$opp, false);
    }

    public function test_droits_et_isolation_par_requetes_http(): void
    {
        $prospect = $this->prospect($this->a);
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['prospect_id' => $prospect]), $this->lignesStandard());
        $base = '/commercial/devis/'.$d->id;
        $corps = ['objet' => 'X', 'prospect_id' => $prospect, 'date_devis' => now()->toDateString(),
            'date_validite' => now()->addDay()->toDateString(), 'lignes' => [['designation' => 'L', 'frequence' => 'ponctuel', 'quantite' => '1', 'prix_unitaire_ht' => '5', 'remise_pourcent' => '0', 'tva_pourcent' => '0']]];

        // Lecture autorisée à tout membre, écriture refusée au comptable.
        $this->http($this->comptable, $this->a)->get($base)->assertOk();
        $this->http($this->comptable, $this->a)->post('/commercial/devis', $corps)->assertForbidden();
        $this->http($this->comptable, $this->a)->post($base.'/envoyer')->assertForbidden();
        $this->http($this->comptable, $this->a)->post($base.'/annuler', ['motif' => 'Tentative sans droit'])->assertForbidden();
        // Compte groupe en lecture : consultation oui, écriture non (même chaîne que le reste de l'application).
        $this->http($this->lecteurGroupe, $this->a)->get($base)->assertOk();
        $this->http($this->lecteurGroupe, $this->a)->post('/commercial/devis', $corps)->assertForbidden();
        // Autre société : le devis n'existe pas.
        $this->http($this->directionB, $this->b)->get($base)->assertNotFound();
        $this->http($this->directionB, $this->b)->get($base.'/imprimer')->assertNotFound();
        $this->http($this->directionB, $this->b)->post($base.'/envoyer')->assertNotFound();
        self::assertSame('brouillon', DB::table('devis_commerciaux_025')->where('id', $d->id)->value('statut'));
        // Sans compte rattaché : refus.
        $this->http($this->sansAcces, $this->a)->get('/commercial/devis')->assertForbidden();
    }

    public function test_pipeline_groupe_consolide_et_reserve_au_groupe(): void
    {
        $envoyer = function (User $u, int $societe, string $nom, array $lignes, ?string $final = null) {
            $this->connecter($u, $societe);
            $p = $this->prospect($societe, $nom);
            $d = $this->svc->creer($u, $this->donnees(['prospect_id' => $p, 'date_devis' => '2097-03-01', 'date_validite' => '2097-12-31']), $lignes);
            if ($final !== 'brouillon') {
                $this->svc->envoyer($u, (int) $d->id);
            }
            if ($final === 'accepte') {
                $this->svc->accepter($u, (int) $d->id, ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto']);
            } elseif ($final === 'refuse') {
                $this->svc->refuser($u, (int) $d->id, 'Budget insuffisant', false);
            } elseif ($final === 'annule') {
                $this->svc->annuler($u, (int) $d->id, 'Demande retirée');
            }
            return $d;
        };
        $envoyer($this->commercial, $this->a, 'A1', $this->lignesRecurrentes(), 'accepte');
        $envoyer($this->commercial, $this->a, 'A2', $this->lignesStandard(), 'refuse');
        $envoyer($this->commercial, $this->a, 'A3', [$this->ligne('Gros matériel', 'ponctuel', '1', '100000.00', '0', '0')], null);
        $envoyer($this->commercial, $this->a, 'A4', $this->lignesStandard(), 'brouillon');
        $envoyer($this->commercial, $this->a, 'A5', $this->lignesStandard(), 'annule');
        $envoyer($this->commercialB, $this->b, 'B1', [$this->ligne('Abonnement', 'mensuel', '1', '10000.00')], 'accepte');

        $s = $this->svc->syntheseGroupe(2097);
        $lignes = array_column($s['lignes'], null, 'id');
        $a = $lignes[$this->a];
        self::assertSame([5, 3, 1, 1, 0, 1], [$a['nombre'], $a['envoyes'], $a['acceptes'], $a['refuses'], $a['expires'], $a['en_cours']]);
        self::assertSame(['100000.00', '200000.00', '40000.00', '50.0'], [$a['montant_en_cours'], $a['montant_signe'], $a['recurrent_mensuel_signe'], $a['taux']]);
        $b = $lignes[$this->b];
        self::assertSame([1, 1, '10000.00', '10000.00', '100.0'], [$b['acceptes'], $b['envoyes'], $b['montant_signe'], $b['recurrent_mensuel_signe'], $b['taux']]);
        self::assertSame([4, 2, 1], [$s['total']['envoyes'], $s['total']['acceptes'], $s['total']['refuses']]);
        self::assertSame(['210000.00', '50000.00', '66.7'], [$s['total']['montant_signe'], $s['total']['recurrent_mensuel_signe'], $s['total']['taux']]);
        self::assertSame(0, $this->svc->syntheseGroupe(2096)['total']['nombre']);

        $this->http($this->admin, $this->a)->get('/groupe/pipeline?annee=2097')->assertOk()->assertSee('Pipeline commercial du groupe');
        $this->http($this->lecteurGroupe, $this->a)->get('/groupe/pipeline')->assertOk();
        $this->http($this->commercial, $this->a)->get('/groupe/pipeline')->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/groupe/pipeline')->assertForbidden();
    }

    // ---------------------------------------------------------------- base de données

    public function test_contraintes_sql_protegent_les_donnees_meme_hors_application(): void
    {
        $prospect = $this->prospect($this->a);
        $base = ['societe_id' => $this->a, 'annee' => 2096, 'sequence' => 1, 'numero' => 'DEV-2096-0001', 'objet' => 'x',
            'prospect_id' => $prospect, 'date_devis' => '2096-01-10', 'date_validite' => '2096-02-10', 'created_at' => now(), 'updated_at' => now()];
        $inserer = static fn (array $l) => DB::table('devis_commerciaux_025')->insert($l);
        $inserer($base);
        $echecs = [
            'sans destinataire' => array_merge($base, ['numero' => 'DEV-2096-0002', 'sequence' => 2, 'prospect_id' => null]),
            'validité avant le devis' => array_merge($base, ['numero' => 'DEV-2096-0003', 'sequence' => 3, 'date_validite' => '2096-01-01']),
            'total négatif' => array_merge($base, ['numero' => 'DEV-2096-0004', 'sequence' => 4, 'total_ht' => '-1.00']),
            'numéro en double' => array_merge($base, ['sequence' => 9]),
            'séquence en double' => array_merge($base, ['numero' => 'DEV-2096-0009']),
        ];
        foreach ($echecs as $cas => $ligne) {
            try {
                $inserer($ligne);
                self::fail('Contrainte attendue : '.$cas);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
        $devisId = (int) DB::table('devis_commerciaux_025')->where('numero', 'DEV-2096-0001')->value('id');
        $ligne = ['societe_id' => $this->a, 'devis_id' => $devisId, 'ordre' => 1, 'designation' => 'L', 'frequence' => 'ponctuel',
            'quantite' => '1.00', 'prix_unitaire_ht' => '1.00', 'total_ht' => '1.00', 'total_tva' => '0.00'];
        DB::table('lignes_devis_commerciaux_025')->insert($ligne);
        foreach (['quantite' => '0.00', 'prix_unitaire_ht' => '-1.00', 'remise_pourcent' => '100.01', 'tva_taux' => '1.5000'] as $champ => $valeur) {
            try {
                DB::table('lignes_devis_commerciaux_025')->insert(array_merge($ligne, [$champ => $valeur, 'ordre' => 2]));
                self::fail('Contrainte attendue sur '.$champ);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
        $clientId = $this->client($this->a);
        DB::table('contrats_clients')->insert(['societe_id' => $this->a, 'client_id' => $clientId, 'reference' => 'CTR-U1', 'objet' => 'o',
            'date_debut' => '2096-01-01', 'periodicite' => 'mensuel', 'montant_ht_previsionnel' => '1.00']);
        $contratId = (int) DB::table('contrats_clients')->where('reference', 'CTR-U1')->value('id');
        DB::table('devis_commerciaux_025')->where('id', $devisId)->update(['contrat_id' => $contratId]);
        try {
            DB::table('devis_commerciaux_025')->insert(array_merge($base, ['numero' => 'DEV-2096-0010', 'sequence' => 10, 'contrat_id' => $contratId]));
            self::fail('Un contrat ne peut provenir que d’un seul devis');
        } catch (QueryException) {
            self::addToAssertionCount(1);
        }
    }

    public function test_routes_et_chaine_de_securite(): void
    {
        $attendues = ['commercial.devis.index' => 'GET', 'commercial.devis.create' => 'GET', 'commercial.devis.store' => 'POST',
            'commercial.devis.show' => 'GET', 'commercial.devis.edit' => 'GET', 'commercial.devis.update' => 'PUT',
            'commercial.devis.envoyer' => 'POST', 'commercial.devis.accepter' => 'POST', 'commercial.devis.refuser' => 'POST',
            'commercial.devis.annuler' => 'POST', 'commercial.devis.dupliquer' => 'POST', 'commercial.devis.convertir' => 'POST',
            'commercial.devis.imprimer' => 'GET', 'pipeline025.index' => 'GET'];
        foreach ($attendues as $nom => $methode) {
            $route = Route::getRoutes()->getByName($nom);
            self::assertNotNull($route, $nom);
            self::assertContains($methode, $route->methods(), $nom);
            $mw = $route->gatherMiddleware();
            self::assertContains('auth', $mw, $nom);
            self::assertContains(VerifierMfaFortitude::class, $mw, $nom);
            self::assertContains(LectureGroupeSeulement::class, $mw, $nom);
        }
        self::assertSame('commercial', \App\Support\ModulesSocietes022::moduleRoute('commercial.devis.convertir'), 'rattaché au module commercial (022)');
    }
}
```

### FILE: phpunit.fortitude025.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 025 — Devis commerciaux et conversion en contrat">
        <file>tests/Unit/DevisCommerciaux025UnitTest.php</file>
        <file>tests/Feature/DevisCommerciaux025FeatureTest.php</file>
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

### FILE: GUIDE_025_DEVIS_COMMERCIAUX.md | MODE: create
````markdown
# Livraison 025 — Devis commerciaux et conversion en contrat

Prérequis : livraisons 022 et 024 installées (le commutateur de modules et les mandats de service s'appliquent aux nouvelles routes).

## Ce que la livraison ajoute
Le cycle de vente complet d'une société : **prospect → opportunité → devis → envoi → acceptation (signature) → contrat**.

- Devis numérotés par société et par année (`DEV-2026-0001`), avec lignes (catalogue ou libres), remise, TVA, fréquence
  (ponctuel, mensuel, trimestriel, annuel), validité et conditions.
- Statuts : brouillon → envoyé → accepté ou refusé ; annulé ; **expiré** (déduit de la date de validité, sans traitement planifié).
- Révision : copie en brouillon avec lien vers le devis d'origine (négociation).
- Conversion d'un devis accepté en **contrat** (brouillon) : périodicité au choix, montant récurrent par période calculé
  exactement (une ligne mensuelle de 30 000 Ar donne 90 000 Ar sur un contrat trimestriel), lignes ponctuelles rappelées dans les notes.
- L'opportunité liée avance toute seule : proposition à l'envoi, gagnée à l'acceptation, perdue au refus si on le demande.
- Tableau de bord par société (devis émis, en cours, à relancer, taux de transformation, récurrent signé par mois)
  et **pipeline consolidé du groupe** (accès groupe).
- Page imprimable (impression ou enregistrement en PDF depuis le navigateur) avec zones de signature.

## Règles de gestion et de sécurité
- Chaque société ne voit que ses devis (scope global) ; une opportunité, un prospect, un client ou une référence d'une autre société est refusé.
- Montants en décimal exact, arrondis au centime ligne par ligne ; le total officiel est toujours recalculé côté serveur.
- Écriture : direction, commercial, accès groupe complet. Lecture : tout membre de la société.
- La conversion exige aussi les droits d'écriture du module Contrats, y compris pour un collaborateur d'une société prestataire (mandat) dont
  le profil est en lecture seule sur les contrats : il peut préparer et faire accepter un devis, pas créer le contrat.
- Créer un client à la conversion reste réservé à la direction (règle existante) ; sinon on choisit un client existant.
- Un devis accepté ne peut plus être annulé ni modifié ; un devis n'est converti qu'une seule fois (contrainte d'unicité en base).
- Les devis historiques de la V2 (table `devis`) ne sont jamais modifiés ; ils restent visibles dans le module Commercial.

## Installation
```cmd
php apply_patch.php livraison_025_devis_commerciaux.md
php artisan migrate
php apply_edits_025.php
php apply_nav_025.php
php artisan optimize:clear
```
`apply_edits_025.php` ajoute un panneau « Devis commerciaux » à la fiche opportunité ; `apply_nav_025.php` ajoute les liens au menu.
Les deux sont sans danger si vous les relancez et sauvegardent les fichiers modifiés dans `.fortitude_backups`.
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1` (supprime les devis natifs).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude025.xml
vendor\bin\phpunit -c phpunit.fortitude024.xml
```

## Recette manuelle
1. Compte commercial ou direction : Commercial > Devis commerciaux > Nouveau devis (ou depuis une opportunité).
2. Choisir des références du catalogue : la désignation, la fréquence, le prix et la TVA se remplissent ; ajouter une ligne ponctuelle et une ligne mensuelle.
3. Enregistrer, puis « Marquer comme envoyé » : l'opportunité passe en « proposition ».
4. Enregistrer l'acceptation (date, signataire) : l'opportunité passe en « gagné ».
5. Convertir en contrat : choisir la périodicité, vérifier le montant par période, créer ; le contrat apparaît en brouillon.
6. Créer une révision d'un devis refusé, la modifier, l'envoyer.
7. Imprimer : la page est propre à l'impression, avec le bloc « Bon pour accord ».
8. Compte groupe : Holding > Pipeline commercial groupe.

## Limites connues
- Les statistiques de performance des commerciaux (021K) lisent encore les devis historiques ; les devis natifs n'y sont pas intégrés.
- Pas de moteur PDF serveur : on utilise l'impression du navigateur.
- Les lignes ponctuelles ne génèrent pas encore de facture : elles sont rappelées dans les notes du contrat.
- Pas de circuit de validation des remises ; « à relancer » est un compteur (validité dans 7 jours), sans notification.
- Le modèle de TVA est un taux par ligne (20 % proposé par défaut).
````
