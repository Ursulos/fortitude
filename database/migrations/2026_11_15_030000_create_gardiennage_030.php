<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gardiennage (Sentinel) — effectifs et présence : agents, postes de garde chez les clients, vacations (planning),
 * pointage d'arrivée et de départ. Données minimales sur les agents (aucune pièce d'identité, aucun salaire).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('agents_030', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->string('matricule', 30);
            $t->string('nom', 100);
            $t->string('prenom', 100);
            $t->string('telephone', 40)->nullable();
            $t->unsignedInteger('user_id')->nullable();
            $t->string('qualification', 200)->nullable();
            $t->date('habilitation_jusqu_au')->nullable();
            $t->enum('statut', ['actif', 'suspendu', 'sorti'])->default('actif');
            $t->date('date_entree');
            $t->date('date_sortie')->nullable();
            $t->string('observations', 500)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'matricule'], 'uq_030_matricule');
            $t->unique(['societe_id', 'user_id'], 'uq_030_agent_user');
            $t->index(['societe_id', 'statut'], 'ix_030_agent_statut');
            $t->foreign('societe_id', 'fk_030_agent_societe')->references('id')->on('societes');
            $t->foreign('user_id', 'fk_030_agent_user')->references('id')->on('users');
            $t->foreign('created_by', 'fk_030_agent_created_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE agents_030 ADD CONSTRAINT chk_030_agent CHECK ((date_sortie IS NULL OR date_sortie >= date_entree) AND (statut <> 'sorti' OR date_sortie IS NOT NULL))");

        Schema::create('postes_garde_030', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedInteger('client_id');
            $t->unsignedBigInteger('site_client_id')->nullable();
            $t->unsignedBigInteger('contrat_id')->nullable();
            $t->string('nom', 150);
            $t->enum('type', ['gardiennage', 'accueil', 'incendie', 'ronde', 'autre'])->default('gardiennage');
            $t->text('consignes')->nullable();
            $t->unsignedTinyInteger('effectif_requis')->default(1);
            $t->boolean('actif')->default(true);
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'client_id', 'nom'], 'uq_030_poste_nom');
            $t->index(['societe_id', 'actif'], 'ix_030_poste_actif');
            $t->foreign('societe_id', 'fk_030_poste_societe')->references('id')->on('societes');
            $t->foreign('client_id', 'fk_030_poste_client')->references('id')->on('clients');
            $t->foreign('site_client_id', 'fk_030_poste_site')->references('id')->on('sites_clients');
            $t->foreign('contrat_id', 'fk_030_poste_contrat')->references('id')->on('contrats_clients');
            $t->foreign('created_by', 'fk_030_poste_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE postes_garde_030 ADD CONSTRAINT chk_030_poste CHECK (effectif_requis BETWEEN 1 AND 50)');

        Schema::create('vacations_030', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('poste_id');
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->dateTime('debut');
            $t->dateTime('fin');
            $t->enum('statut', ['planifiee', 'en_cours', 'terminee', 'absente', 'annulee'])->default('planifiee');
            $t->dateTime('arrivee_le')->nullable();
            $t->dateTime('depart_le')->nullable();
            $t->string('observations', 300)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['societe_id', 'debut'], 'ix_030_vac_periode');
            $t->index(['agent_id', 'statut', 'debut'], 'ix_030_vac_agent');
            $t->index(['poste_id', 'debut'], 'ix_030_vac_poste');
            $t->foreign('societe_id', 'fk_030_vac_societe')->references('id')->on('societes');
            $t->foreign('poste_id', 'fk_030_vac_poste')->references('id')->on('postes_garde_030');
            $t->foreign('agent_id', 'fk_030_vac_agent')->references('id')->on('agents_030');
            $t->foreign('created_by', 'fk_030_vac_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE vacations_030 ADD CONSTRAINT chk_030_vacation CHECK (fin > debut AND TIMESTAMPDIFF(MINUTE, debut, fin) <= 1440 AND (depart_le IS NULL OR arrivee_le IS NOT NULL) AND (arrivee_le IS NULL OR depart_le IS NULL OR depart_le >= arrivee_le))');
    }

    public function down(): void
    {
        Schema::dropIfExists('vacations_030');
        Schema::dropIfExists('postes_garde_030');
        Schema::dropIfExists('agents_030');
    }
};
