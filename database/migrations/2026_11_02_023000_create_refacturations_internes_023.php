<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Refacturation interne de gestion entre sociétés du groupe.
 * Source unique : une ligne porte les DEUX côtés (produit interne chez l'émettrice,
 * charge interne chez la bénéficiaire). Aucune facture, aucun client, aucune TVA.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('refacturations_internes_023', static function (Blueprint $t): void {
            $t->id();
            $t->string('reference', 60);
            $t->unsignedTinyInteger('societe_emettrice_id');
            $t->unsignedTinyInteger('societe_beneficiaire_id');
            $t->date('date_refacturation');
            $t->string('categorie', 40);
            $t->string('libelle', 200);
            $t->decimal('montant', 15, 2);
            $t->enum('statut', ['active', 'annulee'])->default('active');
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('annule_par')->nullable();
            $t->dateTime('annule_le')->nullable();
            $t->string('motif_annulation', 200)->nullable();
            $t->timestamps();
            $t->unique('reference', 'uq_023_reference');
            $t->index(['statut', 'date_refacturation'], 'ix_023_periode');
            $t->index(['societe_emettrice_id', 'statut', 'date_refacturation'], 'ix_023_emettrice');
            $t->index(['societe_beneficiaire_id', 'statut', 'date_refacturation'], 'ix_023_beneficiaire');
            $t->foreign('societe_emettrice_id', 'fk_023_emettrice')->references('id')->on('societes');
            $t->foreign('societe_beneficiaire_id', 'fk_023_beneficiaire')->references('id')->on('societes');
            $t->foreign('created_by', 'fk_023_created_by')->references('id')->on('users');
            $t->foreign('annule_par', 'fk_023_annule_par')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE refacturations_internes_023 ADD CONSTRAINT chk_023_societes CHECK (societe_emettrice_id <> societe_beneficiaire_id)');
        DB::statement('ALTER TABLE refacturations_internes_023 ADD CONSTRAINT chk_023_montant CHECK (montant > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('refacturations_internes_023');
    }
};
