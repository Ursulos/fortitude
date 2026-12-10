<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_references_021', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->string('code', 30);
            $table->string('nom', 160);
            $table->string('categorie', 80)->nullable();
            $table->text('description')->nullable();
            $table->enum('nature', ['produit', 'service']);
            $table->enum('frequence', ['ponctuel', 'mensuel', 'trimestriel', 'annuel'])->default('ponctuel');
            $table->enum('unite', ['unite', 'heure', 'jour', 'mois', 'forfait'])->default('unite');
            $table->decimal('prix_ht', 15, 2)->default('0.00');
            $table->decimal('tva_taux', 5, 4)->default('0.2000');
            $table->boolean('actif')->default(true);
            $table->unsignedInteger('created_by');
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['societe_id', 'code'], 'uq_021_societe_code');
            $table->index(['societe_id', 'actif', 'nature'], 'ix_021_societe_filtre');
            $table->foreign('societe_id', 'fk_021_societe')->references('id')->on('societes');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_references_021');
    }
};
