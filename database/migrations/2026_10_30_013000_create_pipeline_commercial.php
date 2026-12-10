<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Index composites additifs : les lignes V2 et les vues ne sont pas modifiees.
        Schema::table('devis', static function (Blueprint $table): void {
            $table->unique(['societe_id', 'id'], 'uq_013_devis_societe_id');
        });
        Schema::table('proformas', static function (Blueprint $table): void {
            $table->unique(['societe_id', 'id'], 'uq_013_proformas_societe_id');
        });

        Schema::create('prospects', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->string('nom', 200);
            $table->string('contact_nom', 150)->nullable();
            $table->string('telephone', 60)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('source', 100)->nullable();
            $table->enum('statut', ['nouveau', 'qualifie', 'inactif'])->default('nouveau');
            $table->unsignedInteger('client_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['societe_id', 'id'], 'uq_013_prospects_societe_id');
            $table->index(['societe_id', 'statut'], 'ix_013_prospects_statut');
            $table->foreign('societe_id', 'fk_013_prospect_societe')->references('id')->on('societes');
            $table->foreign(['societe_id', 'client_id'], 'fk_013_prospect_client')
                ->references(['societe_id', 'id'])->on('clients');
        });

        Schema::create('opportunites', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->unsignedBigInteger('prospect_id');
            $table->string('titre', 200);
            $table->enum('etape', ['qualification', 'proposition', 'negociation', 'gagne', 'perdu'])->default('qualification');
            $table->decimal('montant_estime_ht', 15, 2)->nullable();
            $table->unsignedTinyInteger('probabilite')->nullable();
            $table->date('cloture_prevue')->nullable();
            $table->unsignedBigInteger('devis_id')->nullable();
            $table->unsignedBigInteger('proforma_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['societe_id', 'id'], 'uq_013_opportunites_societe_id');
            $table->index(['societe_id', 'etape', 'cloture_prevue'], 'ix_013_opportunites_pipeline');
            $table->foreign('societe_id', 'fk_013_opportunite_societe')->references('id')->on('societes');
            $table->foreign(['societe_id', 'prospect_id'], 'fk_013_opportunite_prospect')
                ->references(['societe_id', 'id'])->on('prospects');
            $table->foreign(['societe_id', 'devis_id'], 'fk_013_opportunite_devis')
                ->references(['societe_id', 'id'])->on('devis');
            $table->foreign(['societe_id', 'proforma_id'], 'fk_013_opportunite_proforma')
                ->references(['societe_id', 'id'])->on('proformas');
        });

        Schema::create('activites_commerciales', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->unsignedBigInteger('opportunite_id');
            $table->enum('type', ['appel', 'email', 'visite', 'rendez_vous', 'relance', 'note']);
            $table->dateTime('date_activite');
            $table->text('compte_rendu');
            $table->date('prochaine_relance')->nullable();
            $table->unsignedInteger('created_by');
            $table->timestamps();
            $table->index(['societe_id', 'opportunite_id', 'date_activite'], 'ix_013_activites_date');
            $table->foreign('societe_id', 'fk_013_activite_societe')->references('id')->on('societes');
            $table->foreign(['societe_id', 'opportunite_id'], 'fk_013_activite_opportunite')
                ->references(['societe_id', 'id'])->on('opportunites');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activites_commerciales');
        Schema::dropIfExists('opportunites');
        Schema::dropIfExists('prospects');
        Schema::table('proformas', static function (Blueprint $table): void {
            $table->dropUnique('uq_013_proformas_societe_id');
        });
        Schema::table('devis', static function (Blueprint $table): void {
            $table->dropUnique('uq_013_devis_societe_id');
        });
    }
};
