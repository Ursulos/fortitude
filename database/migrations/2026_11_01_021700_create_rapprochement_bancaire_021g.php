<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('soldes_ouverture_021g', static function (Blueprint $t): void {
            $t->id(); $t->unsignedTinyInteger('societe_id'); $t->unsignedInteger('compte_id');
            $t->date('date_ouverture'); $t->decimal('solde', 17, 2);
            $t->unsignedInteger('created_by')->nullable(); $t->timestamps();
            $t->unique('compte_id', 'uq_021g_ouverture_compte');
            $t->index(['societe_id','compte_id']);
            $t->foreign('societe_id')->references('id')->on('societes');
            $t->foreign('compte_id')->references('id')->on('comptes');
            $t->foreign('created_by')->references('id')->on('users');
        });
        Schema::create('virements_internes_021g', static function (Blueprint $t): void {
            $t->id(); $t->unsignedTinyInteger('societe_id');
            $t->unsignedInteger('compte_source_id'); $t->unsignedInteger('compte_destination_id');
            $t->date('date_virement'); $t->decimal('montant', 15, 2);
            $t->string('reference', 80); $t->enum('statut',['actif','annule'])->default('actif');
            $t->unsignedInteger('created_by')->nullable(); $t->unsignedInteger('annule_par')->nullable();
            $t->timestamp('annule_le')->nullable(); $t->timestamps();
            $t->unique(['societe_id','reference'], 'uq_021g_virement_reference');
            $t->index(['societe_id','date_virement']);
            $t->foreign('societe_id')->references('id')->on('societes');
            $t->foreign('compte_source_id')->references('id')->on('comptes');
            $t->foreign('compte_destination_id')->references('id')->on('comptes');
            $t->foreign('created_by')->references('id')->on('users');
            $t->foreign('annule_par')->references('id')->on('users');
        });
        Schema::create('lignes_releve_021g', static function (Blueprint $t): void {
            $t->id(); $t->unsignedTinyInteger('societe_id'); $t->unsignedInteger('compte_id');
            $t->date('date_operation'); $t->enum('sens',['credit','debit']);
            $t->decimal('montant', 15, 2); $t->string('reference', 100);
            $t->string('libelle', 200); $t->decimal('solde_apres', 17, 2)->nullable();
            $t->enum('statut',['actif','annule'])->default('actif');
            $t->string('source_type', 24)->nullable(); $t->unsignedBigInteger('source_id')->nullable();
            $t->unsignedInteger('created_by')->nullable(); $t->timestamps();
            // Une écriture source ne peut être rapprochée qu'une seule fois, quel que soit le compte.
            $t->unique(['source_type','source_id'], 'uq_021g_source_rapprochee');
            $t->index(['societe_id','compte_id','date_operation'], 'ix_021g_releve_compte_date');
            $t->foreign('societe_id')->references('id')->on('societes');
            $t->foreign('compte_id')->references('id')->on('comptes');
            $t->foreign('created_by')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lignes_releve_021g');
        Schema::dropIfExists('virements_internes_021g');
        Schema::dropIfExists('soldes_ouverture_021g');
    }
};
