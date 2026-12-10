<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

return new class extends Migration {
    public function up(): void
    {
        $sql = File::get(database_path('sql/fortitude_schema_mysql.sql'));
        // Supprimer les commentaires SQL avant de séparer les instructions :
        // certains commentaires du schéma contiennent des points-virgules.
        $sql = preg_replace('/^[\t ]*--[^\r\n]*(?:\r?\n|$)/m', '', $sql);
        $sql = preg_replace('/[\t ]+--[^\r\n]*/m', '', (string) $sql);

        foreach (explode(';', (string) $sql) as $statement) {
            $statement = trim($statement);
            if ($statement !== '') {
                DB::unprepared($statement);
            }
        }
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_stock_articles');
        DB::statement('DROP VIEW IF EXISTS v_recouvrement_clients');
        DB::statement('DROP VIEW IF EXISTS v_factures_calc');

        foreach (['audit_log','appareils_connectes','notification_preferences','notifications',
            'push_subscriptions','mouvements_stock','articles','sav_gestes','resiliations',
            'devis','proformas','fournisseurs_factures','echanges_reclamations','reclamations',
            'actions_recouvrement','recouvrement_dossiers','avoirs','encaissements',
            'factures','clients','listes','commerciaux','comptes','agences',
            'user_societes','users','societes'] as $table) {
            DB::statement("DROP TABLE IF EXISTS `$table`");
        }
    }
};
