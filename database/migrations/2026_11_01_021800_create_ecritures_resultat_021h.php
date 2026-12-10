<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ecritures_resultat_021h', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->date('date_comptable');
            $t->string('reference', 80);
            $t->enum('type', ['charge', 'autre_produit', 'reduction_ventes_ht']);
            $t->string('categorie', 40);
            $t->string('libelle', 200);
            $t->decimal('montant_ht', 15, 2);
            $t->string('reference_piece', 120)->nullable();
            $t->enum('source_type', ['aucune', 'facture_fournisseur', 'avoir_client'])->default('aucune');
            $t->unsignedBigInteger('source_id')->nullable();
            // NULL autorise les écritures libres ; une source active ne peut être comptée deux fois.
            $t->string('source_active_unique', 80)->nullable();
            $t->enum('statut', ['actif', 'annule'])->default('actif');
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('annule_par')->nullable();
            $t->dateTime('annule_le')->nullable();
            $t->string('motif_annulation', 200)->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'reference'], 'uq_021h_reference');
            $t->unique(['societe_id', 'source_active_unique'], 'uq_021h_source_active');
            $t->index(['societe_id', 'statut', 'date_comptable'], 'ix_021h_periode');
            $t->index(['societe_id', 'type', 'categorie'], 'ix_021h_categorie');
            $t->foreign('societe_id')->references('id')->on('societes');
            $t->foreign('created_by')->references('id')->on('users');
            $t->foreign('annule_par')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ecritures_resultat_021h');
    }
};
