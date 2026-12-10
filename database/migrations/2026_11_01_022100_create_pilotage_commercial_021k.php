<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Extensions additives : ne modifie ni proformas, ni devis, ni contrats ou factures.
        Schema::create('objectifs_commerciaux_021k', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedInteger('commercial_id');
            $t->date('periode_debut'); // Toujours le premier jour du mois.
            $t->decimal('objectif_proformas_ht', 15, 2)->default(0);
            $t->unsignedInteger('objectif_contrats')->default(0);
            $t->unsignedInteger('objectif_visites')->default(0);
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('updated_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id','commercial_id','periode_debut'], 'uq_021k_objectif');
            $t->index(['societe_id','periode_debut'], 'ix_021k_objectif_periode');
            $t->foreign('societe_id', 'fk_021k_obj_soc')->references('id')->on('societes');
            $t->foreign('commercial_id', 'fk_021k_obj_com')->references('id')->on('commerciaux');
        });
        Schema::create('journal_performance_021k', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->string('action', 40);
            $t->string('objet_type', 40);
            $t->unsignedBigInteger('objet_id')->nullable();
            $t->json('avant')->nullable();
            $t->json('apres')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['societe_id','created_at'], 'ix_021k_audit_date');
            $t->foreign('societe_id', 'fk_021k_audit_soc')->references('id')->on('societes');
        });
        Schema::create('affectations_commerciales_021k', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->enum('source_type', ['prospect','opportunite','devis','proforma','contrat']);
            $t->unsignedBigInteger('source_id');
            $t->unsignedInteger('commercial_id');
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('updated_by')->nullable();
            $t->timestamps();
            // Polymorphisme contrôlé applicativement : la source est vérifiée dans sa société.
            $t->unique(['societe_id','source_type','source_id'], 'uq_021k_attribution_source');
            $t->index(['societe_id','commercial_id','source_type'], 'ix_021k_attribution_commercial');
            $t->foreign('societe_id', 'fk_021k_aff_soc')->references('id')->on('societes');
            $t->foreign('commercial_id', 'fk_021k_aff_com')->references('id')->on('commerciaux');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('affectations_commerciales_021k');
        Schema::dropIfExists('objectifs_commerciaux_021k');
        Schema::dropIfExists('journal_performance_021k');
    }
};
