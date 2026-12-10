<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('tickets_services', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->unsignedInteger('client_id');
            $table->unsignedBigInteger('site_client_id')->nullable();
            $table->unsignedBigInteger('contrat_id')->nullable();
            // Référence V2 vérifiée par l'application, sans altérer la table existante.
            $table->unsignedBigInteger('reclamation_id')->nullable();
            $table->string('reference', 60);
            $table->enum('type', ['installation', 'panne', 'maintenance', 'controle', 'autre']);
            $table->enum('priorite', ['normale', 'haute', 'urgente'])->default('normale');
            $table->enum('statut', ['ouvert', 'en_cours', 'resolu', 'ferme'])->default('ouvert');
            $table->string('objet', 200);
            $table->text('description');
            $table->date('date_demande');
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['societe_id', 'reference'], 'uq_015_ticket_reference');
            $table->unique(['societe_id', 'id'], 'uq_015_ticket_societe_id');
            $table->index(['societe_id', 'statut', 'priorite', 'date_demande'], 'ix_015_ticket_suivi');
            $table->index(['societe_id', 'client_id'], 'ix_015_ticket_client');
            $table->index(['societe_id', 'reclamation_id'], 'ix_015_ticket_reclamation');
            $table->foreign('societe_id', 'fk_015_ticket_societe')->references('id')->on('societes');
            $table->foreign(['societe_id', 'client_id'], 'fk_015_ticket_client')
                ->references(['societe_id', 'id'])->on('clients');
            $table->foreign(['societe_id', 'site_client_id'], 'fk_015_ticket_site')
                ->references(['societe_id', 'id'])->on('sites_clients');
            $table->foreign(['societe_id', 'contrat_id'], 'fk_015_ticket_contrat')
                ->references(['societe_id', 'id'])->on('contrats_clients');
        });

        Schema::create('interventions_services', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->unsignedBigInteger('ticket_id');
            $table->unsignedInteger('technicien_id')->nullable();
            $table->dateTime('date_prevue');
            $table->enum('statut', ['planifiee', 'terminee', 'annulee'])->default('planifiee');
            $table->dateTime('date_realisation')->nullable();
            $table->text('compte_rendu')->nullable();
            $table->enum('resultat', ['resolu', 'a_suivre'])->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['societe_id', 'date_prevue', 'statut'], 'ix_015_intervention_agenda');
            $table->index(['societe_id', 'ticket_id'], 'ix_015_intervention_ticket');
            $table->foreign('societe_id', 'fk_015_intervention_societe')->references('id')->on('societes');
            $table->foreign(['societe_id', 'ticket_id'], 'fk_015_intervention_ticket')
                ->references(['societe_id', 'id'])->on('tickets_services');
            $table->foreign('technicien_id', 'fk_015_intervention_user')->references('id')->on('users');
        });

        Schema::create('plans_maintenance', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->unsignedInteger('client_id');
            $table->unsignedBigInteger('site_client_id');
            $table->unsignedBigInteger('contrat_id')->nullable();
            $table->string('objet', 200);
            $table->enum('periodicite', ['mensuel', 'trimestriel', 'semestriel', 'annuel']);
            $table->date('prochaine_visite');
            $table->boolean('actif')->default(true);
            $table->text('observations')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['societe_id', 'actif', 'prochaine_visite'], 'ix_015_plan_prochaine');
            $table->foreign('societe_id', 'fk_015_plan_societe')->references('id')->on('societes');
            $table->foreign(['societe_id', 'client_id'], 'fk_015_plan_client')
                ->references(['societe_id', 'id'])->on('clients');
            $table->foreign(['societe_id', 'site_client_id'], 'fk_015_plan_site')
                ->references(['societe_id', 'id'])->on('sites_clients');
            $table->foreign(['societe_id', 'contrat_id'], 'fk_015_plan_contrat')
                ->references(['societe_id', 'id'])->on('contrats_clients');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plans_maintenance');
        Schema::dropIfExists('interventions_services');
        Schema::dropIfExists('tickets_services');
    }
};
