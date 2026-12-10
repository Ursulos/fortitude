<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('previsions_tresorerie', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->string('reference', 60);
            $table->string('libelle', 200);
            $table->enum('sens', ['entree', 'sortie']);
            $table->date('date_prevue');
            $table->decimal('montant_previsionnel', 15, 2);
            $table->enum('fiabilite', ['confirmee', 'probable', 'incertaine']);
            $table->enum('statut', ['active', 'annulee'])->default('active');
            $table->text('observations')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('annule_par')->nullable();
            $table->dateTime('annule_le')->nullable();
            $table->timestamps();
            $table->unique(['societe_id', 'reference'], 'uq_016_prevision_reference');
            $table->unique(['societe_id', 'id'], 'uq_016_prevision_societe_id');
            $table->index(['societe_id', 'statut', 'date_prevue'], 'ix_016_prevision_date');
            $table->foreign('societe_id', 'fk_016_prevision_societe')->references('id')->on('societes');
            $table->foreign('created_by', 'fk_016_prevision_createur')->references('id')->on('users');
            $table->foreign('annule_par', 'fk_016_prevision_annulateur')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('previsions_tresorerie');
    }
};
