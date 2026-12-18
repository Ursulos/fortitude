<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gardiennage et intervention (Sentinel) — flotte de véhicules et journal des sorties : patrouilles, interventions rapides,
 * transport sécurisé, assistance et remorquage. Un véhicule et un conducteur n'ont jamais deux sorties ouvertes en même temps
 * (colonne « ouverte » = 1 tant que la sortie est en cours, NULL ensuite, avec contrainte d'unicité).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('vehicules_033', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->string('immatriculation', 20);
            $t->string('libelle', 100);
            $t->enum('type', ['patrouille', 'intervention', 'transport', 'remorquage', 'liaison', 'autre'])->default('patrouille');
            $t->enum('statut', ['actif', 'maintenance', 'retire'])->default('actif');
            $t->unsignedInteger('kilometrage')->default(0);
            $t->date('assurance_jusqu_au')->nullable();
            $t->date('visite_technique_jusqu_au')->nullable();
            $t->date('entretien_prevu_le')->nullable();
            $t->unsignedInteger('entretien_prevu_km')->nullable();
            $t->string('observations', 500)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'immatriculation'], 'uq_033_immatriculation');
            $t->index(['societe_id', 'statut'], 'ix_033_veh_statut');
            $t->foreign('societe_id', 'fk_033_veh_societe')->references('id')->on('societes');
            $t->foreign('created_by', 'fk_033_veh_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE vehicules_033 ADD CONSTRAINT chk_033_vehicule CHECK (kilometrage <= 2000000)');

        Schema::create('sorties_vehicule_033', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('vehicule_id');
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedBigInteger('poste_id')->nullable();
            $t->unsignedBigInteger('incident_id')->nullable();
            $t->enum('motif', ['patrouille', 'intervention', 'transport', 'remorquage', 'liaison', 'autre']);
            $t->string('objet', 200);
            $t->dateTime('depart_le');
            $t->dateTime('retour_le')->nullable();
            $t->unsignedInteger('km_depart');
            $t->unsignedInteger('km_retour')->nullable();
            $t->enum('statut', ['en_cours', 'terminee', 'annulee'])->default('en_cours');
            $t->unsignedTinyInteger('ouverte')->nullable();
            $t->string('observations', 300)->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['vehicule_id', 'ouverte'], 'uq_033_sortie_vehicule_ouverte');
            $t->unique(['agent_id', 'ouverte'], 'uq_033_sortie_agent_ouverte');
            $t->index(['societe_id', 'depart_le'], 'ix_033_sortie_periode');
            $t->index(['vehicule_id', 'depart_le'], 'ix_033_sortie_vehicule');
            $t->foreign('societe_id', 'fk_033_sortie_societe')->references('id')->on('societes');
            $t->foreign('vehicule_id', 'fk_033_sortie_vehicule')->references('id')->on('vehicules_033');
            $t->foreign('agent_id', 'fk_033_sortie_agent')->references('id')->on('agents_030');
            $t->foreign('poste_id', 'fk_033_sortie_poste')->references('id')->on('postes_garde_030');
            $t->foreign('incident_id', 'fk_033_sortie_incident')->references('id')->on('incidents_031');
            $t->foreign('created_by', 'fk_033_sortie_created_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE sorties_vehicule_033 ADD CONSTRAINT chk_033_sortie CHECK ("
            ."(statut = 'en_cours' AND ouverte = 1 AND retour_le IS NULL AND km_retour IS NULL)"
            ." OR (statut = 'terminee' AND ouverte IS NULL AND retour_le IS NOT NULL AND km_retour IS NOT NULL AND retour_le >= depart_le AND km_retour >= km_depart)"
            ." OR (statut = 'annulee' AND ouverte IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('sorties_vehicule_033');
        Schema::dropIfExists('vehicules_033');
    }
};
