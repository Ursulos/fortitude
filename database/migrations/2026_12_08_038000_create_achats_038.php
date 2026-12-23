<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Demandes d'achat : un coursier ou un responsable d'agence demande l'accord de la direction avant d'acheter, puis déclare l'achat
 * (montant réel et référence de la pièce) que la direction ou la comptabilité vérifie. Un seuil d'approbation automatique, fixé par
 * la direction, évite les validations pour les petits montants. Les « demandeurs » sont des comptes à accès limité aux achats.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('demandeurs_achat_038', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedInteger('user_id');
            $t->unsignedInteger('agence_id')->nullable();
            $t->boolean('actif')->default(true);
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'user_id'], 'uq_038_demandeur');
            $t->foreign('societe_id', 'fk_038_demandeur_societe')->references('id')->on('societes');
            $t->foreign('user_id', 'fk_038_demandeur_user')->references('id')->on('users');
            $t->foreign('agence_id', 'fk_038_demandeur_agence')->references('id')->on('agences');
            $t->foreign('created_by', 'fk_038_demandeur_created_by')->references('id')->on('users');
        });

        Schema::create('parametres_achats_038', static function (Blueprint $t): void {
            $t->unsignedTinyInteger('societe_id')->primary();
            $t->decimal('seuil_approbation_auto', 15, 2)->default(0);
            $t->unsignedTinyInteger('validite_jours')->default(14);
            $t->unsignedInteger('updated_by')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->foreign('societe_id', 'fk_038_parametres_societe')->references('id')->on('societes');
            $t->foreign('updated_by', 'fk_038_parametres_updated_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE parametres_achats_038 ADD CONSTRAINT chk_038_parametres CHECK (seuil_approbation_auto >= 0 AND validite_jours BETWEEN 1 AND 60)');

        Schema::create('demandes_achat_038', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->string('numero', 20)->nullable();
            $t->unsignedInteger('agence_id')->nullable();
            $t->unsignedInteger('demandeur_id');
            $t->string('objet', 200);
            $t->enum('categorie', ['fournitures', 'carburant', 'transport', 'entretien', 'equipement', 'autre'])->default('autre');
            $t->string('fournisseur', 100)->nullable();
            $t->decimal('montant_estime', 15, 2);
            $t->enum('urgence', ['normale', 'urgente'])->default('normale');
            $t->string('justification', 500)->nullable();
            $t->enum('statut', ['demandee', 'approuvee', 'refusee', 'annulee', 'achetee', 'verifiee'])->default('demandee');
            $t->decimal('montant_autorise', 15, 2)->nullable();
            $t->boolean('auto_approuvee')->default(false);
            $t->unsignedInteger('decide_par')->nullable();
            $t->dateTime('decide_le')->nullable();
            $t->string('motif_decision', 300)->nullable();
            $t->date('valide_jusqu_au')->nullable();
            $t->date('achat_le')->nullable();
            $t->decimal('montant_reel', 15, 2)->nullable();
            $t->string('reference_piece', 100)->nullable();
            $t->boolean('depassement')->default(false);
            $t->unsignedInteger('verifie_par')->nullable();
            $t->dateTime('verifie_le')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'numero'], 'uq_038_demande_numero');
            $t->index(['societe_id', 'statut', 'created_at'], 'ix_038_demande_statut');
            $t->index(['demandeur_id', 'created_at'], 'ix_038_demande_demandeur');
            $t->foreign('societe_id', 'fk_038_demande_societe')->references('id')->on('societes');
            $t->foreign('agence_id', 'fk_038_demande_agence')->references('id')->on('agences');
            $t->foreign('demandeur_id', 'fk_038_demande_demandeur')->references('id')->on('users');
            $t->foreign('decide_par', 'fk_038_demande_decide_par')->references('id')->on('users');
            $t->foreign('verifie_par', 'fk_038_demande_verifie_par')->references('id')->on('users');
        });
        DB::statement("ALTER TABLE demandes_achat_038 ADD CONSTRAINT chk_038_demande CHECK ("
            ."montant_estime > 0 AND montant_estime <= 1000000000"
            ." AND (montant_autorise IS NULL OR (montant_autorise > 0 AND montant_autorise <= montant_estime))"
            ." AND (statut NOT IN ('approuvee', 'achetee', 'verifiee') OR (montant_autorise IS NOT NULL AND decide_le IS NOT NULL AND valide_jusqu_au IS NOT NULL AND (decide_par IS NOT NULL OR auto_approuvee = 1)))"
            ." AND (statut <> 'refusee' OR (decide_par IS NOT NULL AND decide_le IS NOT NULL AND motif_decision IS NOT NULL))"
            ." AND (statut NOT IN ('achetee', 'verifiee') OR (achat_le IS NOT NULL AND montant_reel IS NOT NULL AND montant_reel > 0 AND reference_piece IS NOT NULL))"
            ." AND (statut <> 'verifiee' OR (verifie_par IS NOT NULL AND verifie_le IS NOT NULL)))");
    }

    public function down(): void
    {
        Schema::dropIfExists('demandes_achat_038');
        Schema::dropIfExists('parametres_achats_038');
        Schema::dropIfExists('demandeurs_achat_038');
    }
};
