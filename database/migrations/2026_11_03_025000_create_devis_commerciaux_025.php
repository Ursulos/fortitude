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
