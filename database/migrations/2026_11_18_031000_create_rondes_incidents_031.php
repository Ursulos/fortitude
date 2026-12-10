<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gardiennage (Sentinel) — rondes et incidents : rondes à points de contrôle (fréquence attendue), exécutions saisies avec leurs contrôles,
 * main courante des incidents (avec lien éventuel vers un ticket d'intervention).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('rondes_031', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('poste_id');
            $t->string('nom', 150);
            $t->text('consignes')->nullable();
            $t->unsignedSmallInteger('frequence_min')->nullable();
            $t->boolean('actif')->default(true);
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'poste_id', 'nom'], 'uq_031_ronde_nom');
            $t->index(['societe_id', 'actif'], 'ix_031_ronde_actif');
            $t->foreign('societe_id', 'fk_031_ronde_societe')->references('id')->on('societes');
            $t->foreign('poste_id', 'fk_031_ronde_poste')->references('id')->on('postes_garde_030');
            $t->foreign('created_by', 'fk_031_ronde_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE rondes_031 ADD CONSTRAINT chk_031_ronde CHECK (frequence_min IS NULL OR frequence_min BETWEEN 15 AND 720)');

        Schema::create('points_ronde_031', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('ronde_id');
            $t->unsignedSmallInteger('ordre');
            $t->string('libelle', 150);
            $t->string('repere', 80)->nullable();
            $t->boolean('actif')->default(true);
            $t->timestamps();
            $t->unique(['ronde_id', 'libelle'], 'uq_031_point_libelle');
            $t->unique(['ronde_id', 'repere'], 'uq_031_point_repere');
            $t->index(['ronde_id', 'ordre'], 'ix_031_point_ordre');
            $t->foreign('societe_id', 'fk_031_point_societe')->references('id')->on('societes');
            $t->foreign('ronde_id', 'fk_031_point_ronde')->references('id')->on('rondes_031');
        });

        Schema::create('executions_ronde_031', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('ronde_id');
            $t->unsignedBigInteger('vacation_id')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->dateTime('debut');
            $t->dateTime('fin');
            $t->enum('statut', ['complete', 'incomplete']);
            $t->unsignedSmallInteger('nb_points');
            $t->unsignedSmallInteger('nb_ok');
            $t->unsignedSmallInteger('nb_anomalies');
            $t->unsignedSmallInteger('nb_non_visites');
            $t->string('observations', 300)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['societe_id', 'debut'], 'ix_031_exec_periode');
            $t->index(['ronde_id', 'debut'], 'ix_031_exec_ronde');
            $t->index('vacation_id', 'ix_031_exec_vacation');
            $t->foreign('societe_id', 'fk_031_exec_societe')->references('id')->on('societes');
            $t->foreign('ronde_id', 'fk_031_exec_ronde')->references('id')->on('rondes_031');
            $t->foreign('vacation_id', 'fk_031_exec_vacation')->references('id')->on('vacations_030');
            $t->foreign('agent_id', 'fk_031_exec_agent')->references('id')->on('agents_030');
            $t->foreign('created_by', 'fk_031_exec_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE executions_ronde_031 ADD CONSTRAINT chk_031_exec CHECK (fin >= debut AND TIMESTAMPDIFF(MINUTE, debut, fin) <= 480 AND nb_ok + nb_anomalies + nb_non_visites = nb_points)');

        Schema::create('controles_ronde_031', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('execution_id');
            $t->unsignedBigInteger('point_id');
            $t->dateTime('heure')->nullable();
            $t->enum('resultat', ['ok', 'anomalie', 'non_visite']);
            $t->string('note', 300)->nullable();
            $t->unique(['execution_id', 'point_id'], 'uq_031_controle');
            $t->foreign('societe_id', 'fk_031_ctl_societe')->references('id')->on('societes');
            $t->foreign('execution_id', 'fk_031_ctl_exec')->references('id')->on('executions_ronde_031');
            $t->foreign('point_id', 'fk_031_ctl_point')->references('id')->on('points_ronde_031');
        });

        Schema::create('incidents_031', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('poste_id');
            $t->unsignedBigInteger('vacation_id')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedBigInteger('execution_id')->nullable();
            $t->dateTime('survenu_le');
            $t->enum('type', ['intrusion', 'alarme', 'incendie', 'agression', 'degradation', 'vol', 'malaise', 'autre']);
            $t->enum('gravite', ['mineure', 'majeure', 'critique']);
            $t->text('description');
            $t->text('mesures_prises')->nullable();
            $t->enum('statut', ['ouvert', 'suivi', 'clos'])->default('ouvert');
            $t->dateTime('clos_le')->nullable();
            $t->unsignedBigInteger('ticket_id')->nullable();
            $t->unsignedInteger('declare_par')->nullable();
            $t->timestamps();
            $t->index(['societe_id', 'statut', 'survenu_le'], 'ix_031_inc_statut');
            $t->index(['poste_id', 'survenu_le'], 'ix_031_inc_poste');
            $t->unique('ticket_id', 'uq_031_inc_ticket');
            $t->foreign('societe_id', 'fk_031_inc_societe')->references('id')->on('societes');
            $t->foreign('poste_id', 'fk_031_inc_poste')->references('id')->on('postes_garde_030');
            $t->foreign('vacation_id', 'fk_031_inc_vacation')->references('id')->on('vacations_030');
            $t->foreign('agent_id', 'fk_031_inc_agent')->references('id')->on('agents_030');
            $t->foreign('execution_id', 'fk_031_inc_exec')->references('id')->on('executions_ronde_031');
            $t->foreign('ticket_id', 'fk_031_inc_ticket')->references('id')->on('tickets_services');
            $t->foreign('declare_par', 'fk_031_inc_declare_par')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE incidents_031 ADD CONSTRAINT chk_031_incident CHECK ((statut = 'clos' AND clos_le IS NOT NULL) OR (statut <> 'clos' AND clos_le IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('incidents_031');
        Schema::dropIfExists('controles_ronde_031');
        Schema::dropIfExists('executions_ronde_031');
        Schema::dropIfExists('points_ronde_031');
        Schema::dropIfExists('rondes_031');
    }
};
