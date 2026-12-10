<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('contrats_clients', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->unsignedInteger('client_id');
            $table->unsignedBigInteger('site_client_id')->nullable();
            $table->unsignedBigInteger('proforma_id')->nullable();
            $table->unsignedBigInteger('opportunite_id')->nullable();
            $table->string('reference', 60);
            $table->string('objet', 200);
            $table->enum('statut', ['brouillon', 'actif', 'suspendu', 'clos'])->default('brouillon');
            $table->date('date_debut');
            $table->date('date_fin')->nullable();
            $table->enum('periodicite', ['mensuel', 'trimestriel', 'semestriel', 'annuel']);
            // Prévision HT, jamais une facture ni une écriture de CA.
            $table->decimal('montant_ht_previsionnel', 15, 2);
            $table->text('notes')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['societe_id', 'reference'], 'uq_014_contrat_reference');
            $table->unique(['societe_id', 'id'], 'uq_014_contrat_societe_id');
            $table->index(['societe_id', 'statut', 'date_fin'], 'ix_014_contrat_statut_fin');
            $table->foreign('societe_id', 'fk_014_contrat_societe')->references('id')->on('societes');
            $table->foreign(['societe_id', 'client_id'], 'fk_014_contrat_client')
                ->references(['societe_id', 'id'])->on('clients');
            $table->foreign(['societe_id', 'site_client_id'], 'fk_014_contrat_site')
                ->references(['societe_id', 'id'])->on('sites_clients');
            $table->foreign(['societe_id', 'proforma_id'], 'fk_014_contrat_proforma')
                ->references(['societe_id', 'id'])->on('proformas');
            $table->foreign(['societe_id', 'opportunite_id'], 'fk_014_contrat_opportunite')
                ->references(['societe_id', 'id'])->on('opportunites');
        });

        Schema::create('echeances_contrat', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->unsignedBigInteger('contrat_id');
            $table->unsignedInteger('numero_periode');
            $table->date('date_debut_periode');
            $table->date('date_fin_periode');
            $table->date('date_prevue');
            $table->decimal('montant_ht_previsionnel', 15, 2);
            $table->enum('statut', ['planifiee', 'prete_a_controler'])->default('planifiee');
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['societe_id', 'contrat_id', 'numero_periode'], 'uq_014_echeance_periode');
            $table->index(['societe_id', 'statut', 'date_prevue'], 'ix_014_echeance_a_traiter');
            $table->foreign('societe_id', 'fk_014_echeance_societe')->references('id')->on('societes');
            $table->foreign(['societe_id', 'contrat_id'], 'fk_014_echeance_contrat')
                ->references(['societe_id', 'id'])->on('contrats_clients');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('echeances_contrat');
        Schema::dropIfExists('contrats_clients');
    }
};
