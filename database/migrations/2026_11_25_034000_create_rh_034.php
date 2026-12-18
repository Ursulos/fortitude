<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ressources humaines (Asteria) — dossiers du personnel et congés. Données volontairement minimales : ni salaire, ni pièce
 * d'identité, ni donnée de santé ou de famille. Un congé ne chevauche jamais l'année civile suivante (à scinder).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('salaries_034', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->string('matricule', 30);
            $t->string('nom', 100);
            $t->string('prenom', 100);
            $t->string('fonction', 150);
            $t->enum('type_contrat', ['cdi', 'cdd', 'essai', 'stage', 'prestataire'])->default('cdi');
            $t->date('date_entree');
            $t->date('date_fin_contrat')->nullable();
            $t->date('date_sortie')->nullable();
            $t->enum('statut', ['actif', 'suspendu', 'sorti'])->default('actif');
            $t->string('telephone', 40)->nullable();
            $t->string('email', 150)->nullable();
            $t->unsignedInteger('user_id')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedTinyInteger('conges_annuels_jours')->default(30);
            $t->string('observations', 500)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'matricule'], 'uq_034_matricule');
            $t->unique(['societe_id', 'user_id'], 'uq_034_salarie_user');
            $t->unique(['societe_id', 'agent_id'], 'uq_034_salarie_agent');
            $t->index(['societe_id', 'statut'], 'ix_034_salarie_statut');
            $t->foreign('societe_id', 'fk_034_salarie_societe')->references('id')->on('societes');
            $t->foreign('user_id', 'fk_034_salarie_user')->references('id')->on('users');
            $t->foreign('agent_id', 'fk_034_salarie_agent')->references('id')->on('agents_030');
            $t->foreign('created_by', 'fk_034_salarie_created_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE salaries_034 ADD CONSTRAINT chk_034_salarie CHECK ("
            ."(date_sortie IS NULL OR date_sortie >= date_entree) AND (date_fin_contrat IS NULL OR date_fin_contrat >= date_entree)"
            ." AND ((statut = 'sorti' AND date_sortie IS NOT NULL) OR (statut <> 'sorti' AND date_sortie IS NULL))"
            ." AND conges_annuels_jours <= 60)");

        Schema::create('conges_034', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('salarie_id');
            $t->enum('type', ['annuel', 'maladie', 'maternite', 'paternite', 'permission', 'sans_solde', 'autre']);
            $t->date('debut');
            $t->date('fin');
            $t->decimal('jours', 4, 1);
            $t->enum('statut', ['demande', 'approuve', 'refuse', 'annule'])->default('demande');
            $t->string('motif', 300)->nullable();
            $t->unsignedInteger('decide_par')->nullable();
            $t->dateTime('decide_le')->nullable();
            $t->string('motif_decision', 300)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['societe_id', 'statut', 'debut'], 'ix_034_conge_statut');
            $t->index(['salarie_id', 'debut'], 'ix_034_conge_salarie');
            $t->foreign('societe_id', 'fk_034_conge_societe')->references('id')->on('societes');
            $t->foreign('salarie_id', 'fk_034_conge_salarie')->references('id')->on('salaries_034');
            $t->foreign('decide_par', 'fk_034_conge_decide_par')->references('id')->on('users');
            $t->foreign('created_by', 'fk_034_conge_created_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE conges_034 ADD CONSTRAINT chk_034_conge CHECK ("
            ."fin >= debut AND YEAR(debut) = YEAR(fin) AND jours > 0 AND jours <= 200"
            ." AND (statut NOT IN ('approuve', 'refuse') OR (decide_par IS NOT NULL AND decide_le IS NOT NULL)))");
    }

    public function down(): void
    {
        Schema::dropIfExists('conges_034');
        Schema::dropIfExists('salaries_034');
    }
};
