<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mandats de service entre sociétés du groupe : la société prestataire P rend le service S à la société cliente C.
 * Les accès qui en découlent sont des lignes DÉRIVÉES de user_societes (colonne mandat_id), recalculées
 * par un service unique ; tout le code de contrôle existant continue de lire user_societes.
 */
return new class extends Migration {
    private const ROLES_ANCIENS = "'direction','comptable','recouvrement','commercial','stock','lecteur'";
    private const ROLES_NOUVEAUX = "'direction','comptable','recouvrement','commercial','stock','lecteur','juridique','intervenant'";

    public function up(): void
    {
        Schema::create('mandats_service_024', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_prestataire_id');
            $t->unsignedTinyInteger('societe_cliente_id');
            $t->string('service', 30);
            $t->boolean('actif')->default(true);
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('revoque_par')->nullable();
            $t->dateTime('revoque_le')->nullable();
            $t->string('motif_revocation', 200)->nullable();
            $t->timestamps();
            $t->unique(['societe_prestataire_id', 'societe_cliente_id', 'service'], 'uq_024_mandat');
            $t->index(['actif', 'societe_cliente_id'], 'ix_024_actif_cliente');
            $t->foreign('societe_prestataire_id', 'fk_024_prestataire')->references('id')->on('societes');
            $t->foreign('societe_cliente_id', 'fk_024_cliente')->references('id')->on('societes');
            $t->foreign('created_by', 'fk_024_created_by')->references('id')->on('users');
            $t->foreign('revoque_par', 'fk_024_revoque_par')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE mandats_service_024 ADD CONSTRAINT chk_024_societes CHECK (societe_prestataire_id <> societe_cliente_id)');

        Schema::table('user_societes', static function (Blueprint $t): void {
            $t->unsignedBigInteger('mandat_id')->nullable();
            $t->index('mandat_id', 'ix_024_us_mandat');
            $t->foreign('mandat_id', 'fk_024_us_mandat')->references('id')->on('mandats_service_024');
        });
        DB::statement('ALTER TABLE user_societes MODIFY role ENUM('.self::ROLES_NOUVEAUX.') NOT NULL');

        Schema::table('users', static function (Blueprint $t): void {
            $t->unsignedTinyInteger('societe_appartenance_id')->nullable();
            $t->index('societe_appartenance_id', 'ix_024_users_appartenance');
            $t->foreign('societe_appartenance_id', 'fk_024_users_appartenance')->references('id')->on('societes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', static function (Blueprint $t): void {
            $t->dropForeign('fk_024_users_appartenance');
            $t->dropIndex('ix_024_users_appartenance');
            $t->dropColumn('societe_appartenance_id');
        });
        DB::table('user_societes')->where(static function ($q): void {
            $q->whereNotNull('mandat_id')->orWhereIn('role', ['juridique', 'intervenant']);
        })->delete();
        Schema::table('user_societes', static function (Blueprint $t): void {
            $t->dropForeign('fk_024_us_mandat');
            $t->dropIndex('ix_024_us_mandat');
            $t->dropColumn('mandat_id');
        });
        DB::statement('ALTER TABLE user_societes MODIFY role ENUM('.self::ROLES_ANCIENS.') NOT NULL');
        Schema::dropIfExists('mandats_service_024');
    }
};
