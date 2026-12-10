<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('decaissements_021f', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->string('reference', 60);
            $table->date('date_paiement');
            $table->string('beneficiaire', 160);
            $table->string('libelle', 200);
            $table->string('categorie', 32);
            $table->decimal('montant', 15, 2);
            $table->string('mode_paiement', 24);
            $table->unsignedInteger('compte_id')->nullable();
            $table->unsignedBigInteger('fournisseur_facture_id')->nullable();
            $table->string('reference_piece', 100)->nullable();
            $table->text('observations')->nullable();
            $table->enum('statut', ['actif','annule'])->default('actif');
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('annule_par')->nullable();
            $table->dateTime('annule_le')->nullable();
            $table->timestamps();
            $table->unique(['societe_id','reference'], 'uq_021f_decaissement_reference');
            $table->index(['societe_id','statut','date_paiement'], 'ix_021f_decaissement_date');
            $table->index(['societe_id','categorie','date_paiement'], 'ix_021f_decaissement_categorie');
            $table->foreign('societe_id', 'fk_021f_societe')->references('id')->on('societes');
            $table->foreign('compte_id', 'fk_021f_compte')->references('id')->on('comptes');
            $table->foreign('fournisseur_facture_id', 'fk_021f_facture_fournisseur')
                ->references('id')->on('fournisseurs_factures');
            $table->foreign('created_by', 'fk_021f_createur')->references('id')->on('users');
            $table->foreign('annule_par', 'fk_021f_annulateur')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('decaissements_021f');
    }
};
