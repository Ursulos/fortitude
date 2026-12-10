<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lien entre un devis accepté et la facture émise pour ses lignes ponctuelles.
 * Un devis ne donne lieu qu'à UNE facture de ses lignes ponctuelles, et une facture ne provient que d'un seul devis.
 * La facture reste une facture ordinaire (table `factures`) : ce lien ne la modifie pas.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('facturations_devis_026', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('devis_id');
            $t->unsignedBigInteger('facture_id');
            $t->decimal('montant_ht', 15, 2);
            $t->decimal('montant_tva', 15, 2);
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique('devis_id', 'uq_026_devis');
            $t->unique('facture_id', 'uq_026_facture');
            $t->index('societe_id', 'ix_026_societe');
            $t->foreign('societe_id', 'fk_026_societe')->references('id')->on('societes');
            $t->foreign('devis_id', 'fk_026_devis')->references('id')->on('devis_commerciaux_025');
            $t->foreign('facture_id', 'fk_026_facture')->references('id')->on('factures');
            $t->foreign('created_by', 'fk_026_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE facturations_devis_026 ADD CONSTRAINT chk_026_montants CHECK (montant_ht > 0 AND montant_tva >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('facturations_devis_026');
    }
};
