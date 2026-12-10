<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('taches_operationnelles', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->unsignedInteger('responsable_user_id');
            $table->unsignedInteger('created_by');
            $table->unsignedInteger('client_id')->nullable();
            $table->unsignedBigInteger('ticket_id')->nullable();
            $table->unsignedBigInteger('contrat_id')->nullable();
            $table->string('titre', 180);
            $table->text('description')->nullable();
            $table->enum('priorite', ['normale', 'haute', 'urgente'])->default('normale');
            $table->enum('statut', ['a_faire', 'en_cours', 'terminee', 'annulee'])->default('a_faire');
            $table->date('echeance_le');
            $table->dateTime('terminee_at')->nullable();
            $table->timestamps();
            $table->unique(['societe_id', 'id'], 'uq_018_tache_societe_id');
            $table->index(['societe_id', 'responsable_user_id', 'statut', 'echeance_le'], 'ix_018_travail_user');
            $table->index(['societe_id', 'statut', 'echeance_le'], 'ix_018_travail_echeance');
            $table->foreign('societe_id', 'fk_018_tache_societe')->references('id')->on('societes');
            $table->foreign('responsable_user_id', 'fk_018_tache_responsable')->references('id')->on('users');
            $table->foreign('created_by', 'fk_018_tache_createur')->references('id')->on('users');
            $table->foreign(['societe_id', 'client_id'], 'fk_018_tache_client')
                ->references(['societe_id', 'id'])->on('clients');
            $table->foreign(['societe_id', 'ticket_id'], 'fk_018_tache_ticket')
                ->references(['societe_id', 'id'])->on('tickets_services');
            $table->foreign(['societe_id', 'contrat_id'], 'fk_018_tache_contrat')
                ->references(['societe_id', 'id'])->on('contrats_clients');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taches_operationnelles');
    }
};
