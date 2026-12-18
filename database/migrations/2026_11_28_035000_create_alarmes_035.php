<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Télésurveillance (Aegis) — abonnés (sites surveillés), contacts d'urgence, alarmes et journal de traitement.
 * Le mot de passe verbal de levée de doute n'est jamais stocké en clair (colonne chiffrée). Le journal d'une alarme est
 * un historique : l'application n'y modifie ni ne supprime jamais de ligne.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('abonnes_alarme_035', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('site_client_id');
            $t->unsignedBigInteger('contrat_id')->nullable();
            $t->string('numero_abonne', 30);
            $t->enum('statut', ['actif', 'suspendu', 'resilie'])->default('actif');
            $t->string('transmetteur_reference', 80)->nullable();
            $t->string('consignes_operateur', 1000)->nullable();
            $t->text('mot_de_passe_chiffre')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique('site_client_id', 'uq_035_abonne_site');
            $t->unique(['societe_id', 'numero_abonne'], 'uq_035_abonne_numero');
            $t->foreign('societe_id', 'fk_035_abonne_societe')->references('id')->on('societes');
            $t->foreign('site_client_id', 'fk_035_abonne_site')->references('id')->on('sites_clients');
            $t->foreign('contrat_id', 'fk_035_abonne_contrat')->references('id')->on('contrats_clients');
            $t->foreign('created_by', 'fk_035_abonne_created_by')->references('id')->on('users');
        });

        Schema::create('contacts_urgence_035', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('abonne_id');
            $t->unsignedTinyInteger('ordre');
            $t->string('nom', 100);
            $t->enum('lien', ['responsable', 'proprietaire', 'gardien', 'voisin', 'famille', 'technicien', 'autre'])->default('responsable');
            $t->string('telephone', 40);
            $t->boolean('actif')->default(true);
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['abonne_id', 'ordre'], 'uq_035_contact_ordre');
            $t->foreign('societe_id', 'fk_035_contact_societe')->references('id')->on('societes');
            $t->foreign('abonne_id', 'fk_035_contact_abonne')->references('id')->on('abonnes_alarme_035');
            $t->foreign('created_by', 'fk_035_contact_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE contacts_urgence_035 ADD CONSTRAINT chk_035_contact CHECK (ordre BETWEEN 1 AND 10)');

        Schema::create('alarmes_035', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('abonne_id');
            $t->enum('type', ['intrusion', 'panique', 'incendie', 'autoprotection', 'technique', 'coupure', 'test']);
            $t->string('zone', 60)->nullable();
            $t->enum('source', ['manuelle', 'import'])->default('manuelle');
            $t->unsignedTinyInteger('priorite');
            $t->unsignedSmallInteger('delai_cible_secondes');
            $t->dateTime('recu_le');
            $t->enum('statut', ['nouvelle', 'en_traitement', 'levee_doute', 'intervention', 'cloturee'])->default('nouvelle');
            $t->unsignedInteger('operateur_id')->nullable();
            $t->dateTime('prise_en_charge_le')->nullable();
            $t->dateTime('intervention_demandee_le')->nullable();
            $t->enum('resultat', ['fausse_alarme', 'alarme_confirmee', 'test', 'technique', 'sans_suite'])->nullable();
            $t->string('commentaire_cloture', 500)->nullable();
            $t->dateTime('cloture_le')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->index(['societe_id', 'statut', 'priorite', 'recu_le'], 'ix_035_alarme_file');
            $t->index(['abonne_id', 'recu_le'], 'ix_035_alarme_abonne');
            $t->foreign('societe_id', 'fk_035_alarme_societe')->references('id')->on('societes');
            $t->foreign('abonne_id', 'fk_035_alarme_abonne')->references('id')->on('abonnes_alarme_035');
            $t->foreign('operateur_id', 'fk_035_alarme_operateur')->references('id')->on('users');
            $t->foreign('created_by', 'fk_035_alarme_created_by')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE alarmes_035 ADD CONSTRAINT chk_035_alarme CHECK ("
            ."((statut = 'nouvelle' AND operateur_id IS NULL AND prise_en_charge_le IS NULL AND resultat IS NULL AND cloture_le IS NULL)"
            ." OR (statut IN ('en_traitement', 'levee_doute', 'intervention') AND operateur_id IS NOT NULL AND prise_en_charge_le IS NOT NULL AND resultat IS NULL AND cloture_le IS NULL)"
            ." OR (statut = 'cloturee' AND operateur_id IS NOT NULL AND prise_en_charge_le IS NOT NULL AND resultat IS NOT NULL AND cloture_le IS NOT NULL AND cloture_le >= prise_en_charge_le))"
            ." AND (prise_en_charge_le IS NULL OR prise_en_charge_le >= recu_le))");

        Schema::create('actions_alarme_035', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('alarme_id');
            $t->dateTime('horodatage');
            $t->enum('type', ['prise_en_charge', 'appel_contact', 'appel_site', 'forces_ordre', 'intervention', 'arrivee_site', 'note', 'cloture']);
            $t->unsignedBigInteger('contact_id')->nullable();
            $t->enum('resultat', ['joint', 'injoignable', 'pas_de_reponse', 'mot_de_passe_correct', 'mot_de_passe_incorrect'])->nullable();
            $t->string('commentaire', 500)->nullable();
            $t->unsignedInteger('user_id');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['alarme_id', 'horodatage'], 'ix_035_action_alarme');
            $t->foreign('societe_id', 'fk_035_action_societe')->references('id')->on('societes');
            $t->foreign('alarme_id', 'fk_035_action_alarme')->references('id')->on('alarmes_035');
            $t->foreign('contact_id', 'fk_035_action_contact')->references('id')->on('contacts_urgence_035');
            $t->foreign('user_id', 'fk_035_action_user')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('actions_alarme_035');
        Schema::dropIfExists('alarmes_035');
        Schema::dropIfExists('contacts_urgence_035');
        Schema::dropIfExists('abonnes_alarme_035');
    }
};
