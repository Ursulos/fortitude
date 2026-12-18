<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comptes utilisateurs du groupe : indicateur « changement de mot de passe obligatoire » (mot de passe temporaire
 * remis par la direction groupe) et date du dernier changement. Aucune donnée existante n'est modifiée.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', static function (Blueprint $t): void {
            $t->boolean('doit_changer_mot_de_passe')->default(false);
            $t->dateTime('mot_de_passe_change_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', static function (Blueprint $t): void {
            $t->dropColumn(['doit_changer_mot_de_passe', 'mot_de_passe_change_le']);
        });
    }
};
