<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // La cle composee evite qu'un contact/site soit rattache a un client d'une autre societe.
        Schema::table('clients', static function (Blueprint $table): void {
            $table->unique(['societe_id', 'id'], 'uq_012_clients_societe_id');
        });

        Schema::create('contacts_clients', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->unsignedInteger('client_id');
            $table->string('nom', 150);
            $table->string('fonction', 100)->nullable();
            $table->string('telephone', 60)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('type_contact', 40)->nullable();
            $table->string('canal_prefere', 30)->nullable();
            $table->boolean('contact_autorise')->nullable();
            $table->string('consentement_source', 120)->nullable();
            $table->dateTime('consentement_date')->nullable();
            $table->boolean('est_principal')->default(false);
            $table->boolean('actif')->default(true);
            $table->timestamps();
            $table->unique(['societe_id', 'id'], 'uq_012_contact_societe_id');
            $table->index(['societe_id', 'client_id', 'actif'], 'ix_012_contact_client');
            $table->foreign(['societe_id', 'client_id'], 'fk_012_contact_client')
                ->references(['societe_id', 'id'])->on('clients');
            $table->foreign('societe_id', 'fk_012_contact_societe')->references('id')->on('societes');
        });

        Schema::create('sites_clients', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->unsignedInteger('client_id');
            $table->string('code', 40);
            $table->string('nom', 150);
            $table->string('adresse', 250)->nullable();
            $table->string('commune', 100)->nullable();
            $table->string('ville', 100)->nullable();
            $table->text('consignes_non_sensibles')->nullable();
            $table->boolean('actif')->default(true);
            $table->timestamps();
            $table->unique(['societe_id', 'code'], 'uq_012_site_code');
            $table->unique(['societe_id', 'id'], 'uq_012_site_societe_id');
            $table->index(['societe_id', 'client_id'], 'ix_012_site_client');
            $table->foreign(['societe_id', 'client_id'], 'fk_012_site_client')
                ->references(['societe_id', 'id'])->on('clients');
            $table->foreign('societe_id', 'fk_012_site_societe')->references('id')->on('societes');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sites_clients');
        Schema::dropIfExists('contacts_clients');
        Schema::table('clients', static function (Blueprint $table): void {
            $table->dropUnique('uq_012_clients_societe_id');
        });
    }
};
