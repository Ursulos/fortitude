<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1) Facturation par tranches : un devis peut donner lieu à plusieurs factures (acompte, tranches intermédiaires, solde).
 *    Les liens existants (une facture pour tout le ponctuel) deviennent des « solde » de rang 1 : aucune donnée à reprendre.
 * 2) Journal des relances de devis (qui a relancé quel client, quand, comment, et quand relancer à nouveau).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('facturations_devis_026', static function (Blueprint $t): void {
            $t->enum('nature', ['acompte', 'intermediaire', 'solde'])->default('solde');
            $t->unsignedSmallInteger('rang')->default(1);
            // Le nouvel index commence par devis_id : il sert aussi la clé étrangère avant la suppression de l'ancien.
            $t->unique(['devis_id', 'rang'], 'uq_027_devis_rang');
        });
        Schema::table('facturations_devis_026', static function (Blueprint $t): void {
            $t->dropUnique('uq_026_devis');
        });
        DB::statement('ALTER TABLE facturations_devis_026 ADD CONSTRAINT chk_027_rang CHECK (rang >= 1)');

        Schema::create('relances_devis_027', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('devis_id');
            $t->date('date_relance');
            $t->enum('canal', ['telephone', 'email', 'visite', 'whatsapp', 'autre']);
            $t->string('note', 500);
            $t->date('prochaine_relance')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['devis_id', 'id'], 'ix_027_devis');
            $t->index(['societe_id', 'prochaine_relance'], 'ix_027_societe');
            $t->foreign('societe_id', 'fk_027_societe')->references('id')->on('societes');
            $t->foreign('devis_id', 'fk_027_devis')->references('id')->on('devis_commerciaux_025');
            $t->foreign('created_by', 'fk_027_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE relances_devis_027 ADD CONSTRAINT chk_027_prochaine CHECK (prochaine_relance IS NULL OR prochaine_relance > date_relance)');
    }

    /** Retour arrière : les tranches au-delà de la première ne peuvent plus exister (les factures, elles, restent intactes). */
    public function down(): void
    {
        Schema::dropIfExists('relances_devis_027');
        DB::table('facturations_devis_026')->where('rang', '>', 1)->delete();
        Schema::table('facturations_devis_026', static function (Blueprint $t): void {
            $t->unique('devis_id', 'uq_026_devis');
        });
        DB::statement('ALTER TABLE facturations_devis_026 DROP CONSTRAINT chk_027_rang');
        Schema::table('facturations_devis_026', static function (Blueprint $t): void {
            $t->dropUnique('uq_027_devis_rang');
            $t->dropColumn(['nature', 'rang']);
        });
    }
};
