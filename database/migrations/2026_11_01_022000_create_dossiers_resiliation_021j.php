<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('dossiers_resiliation_021j', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('resiliation_id');
            $t->unsignedBigInteger('contrat_id');
            $t->unsignedInteger('client_id');
            $t->unsignedBigInteger('site_client_id')->nullable();
            $t->enum('nature', ['resiliation', 'suspension', 'retrait']);
            $t->enum('statut', ['demande', 'validee', 'cloturee', 'annulee'])->default('demande');
            $t->date('date_effet');
            $t->string('motif', 180);
            $t->text('observations')->nullable();
            $t->string('reference_demande', 80);
            $t->dateTime('valide_le')->nullable();
            $t->dateTime('cloture_le')->nullable();
            $t->boolean('controle_financier_effectue')->default(false);
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('valide_by')->nullable();
            $t->unsignedInteger('cloture_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'resiliation_id'], 'uq_021j_legacy');
            $t->unique(['societe_id', 'reference_demande'], 'uq_021j_reference');
            $t->index(['societe_id', 'statut', 'date_effet'], 'ix_021j_direction');
            $t->index(['societe_id', 'contrat_id', 'statut'], 'ix_021j_contrat');
            $t->foreign('societe_id', 'fk_021j_societe')->references('id')->on('societes');
            $t->foreign('resiliation_id', 'fk_021j_legacy')->references('id')->on('resiliations');
            $t->foreign('contrat_id', 'fk_021j_contrat')->references('id')->on('contrats_clients');
            $t->foreign('client_id', 'fk_021j_client')->references('id')->on('clients');
            $t->foreign('site_client_id', 'fk_021j_site')->references('id')->on('sites_clients');
        });
        Schema::create('materiel_resiliation_021j', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('dossier_id');
            $t->unsignedInteger('article_id');
            $t->unsignedBigInteger('site_client_id')->nullable();
            $t->string('numero_serie', 80)->nullable();
            $t->decimal('quantite_attendue', 12, 2);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['societe_id', 'dossier_id'], 'ix_021j_mat_dossier');
            $t->foreign('dossier_id', 'fk_021j_mat_dossier')->references('id')->on('dossiers_resiliation_021j');
            $t->foreign('article_id', 'fk_021j_mat_article')->references('id')->on('articles');
            $t->foreign('site_client_id', 'fk_021j_mat_site')->references('id')->on('sites_clients');
        });
        Schema::table('echeances_contrat', static function (Blueprint $t): void {
            $t->boolean('bloquee_021j')->default(false);
            $t->unsignedBigInteger('dossier_blocage_021j')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('echeances_contrat', static function (Blueprint $t): void {
            $t->dropColumn(['bloquee_021j', 'dossier_blocage_021j']);
        });
        Schema::dropIfExists('materiel_resiliation_021j');
        Schema::dropIfExists('dossiers_resiliation_021j');
    }
};
