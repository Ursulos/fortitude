<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Complète les tables V2 existantes : pas de stock parallèle et aucune écriture historique effacée.
        Schema::table('articles', static function (Blueprint $t): void {
            $t->boolean('suivi_serie_021i')->default(false);
        });
        Schema::table('mouvements_stock', static function (Blueprint $t): void {
            $t->unsignedBigInteger('site_client_id_021i')->nullable();
            $t->unsignedBigInteger('resiliation_id_021i')->nullable();
            $t->uuid('operation_uuid_021i')->nullable();
            $t->index(['societe_id','article_id','client_id','site_client_id_021i'], 'ix_021i_installations');
            $t->index(['societe_id','article_id','numero_serie'], 'ix_021i_series');
            $t->index(['societe_id','resiliation_id_021i'], 'ix_021i_resiliation');
            $t->unique(['societe_id','operation_uuid_021i'], 'uq_021i_operation');
            $t->foreign(['societe_id','site_client_id_021i'], 'fk_021i_site_societe')
                ->references(['societe_id','id'])->on('sites_clients');
            $t->foreign('resiliation_id_021i','fk_021i_resiliation')
                ->references('id')->on('resiliations');
        });
    }

    public function down(): void
    {
        Schema::table('mouvements_stock', static function (Blueprint $t): void {
            $t->dropForeign('fk_021i_site_societe');
            $t->dropForeign('fk_021i_resiliation');
            $t->dropUnique('uq_021i_operation');
            $t->dropIndex('ix_021i_installations');
            $t->dropIndex('ix_021i_series');
            $t->dropIndex('ix_021i_resiliation');
            $t->dropColumn(['site_client_id_021i','resiliation_id_021i','operation_uuid_021i']);
        });
        Schema::table('articles', static function (Blueprint $t): void {
            $t->dropColumn('suivi_serie_021i');
        });
    }
};
