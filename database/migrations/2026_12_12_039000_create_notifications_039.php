<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Notifications. Les notifications ne sont PAS stockées : elles sont calculées à partir de l'état des données (demandes à valider,
 * alarmes en attente...), donc toujours exactes et sans doublon. Ces tables ne gardent que ce qui a été lu, ce qui a déjà été
 * envoyé par e-mail et les préférences de chaque utilisateur.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('notifications_lues_039', static function (Blueprint $t): void {
            $t->unsignedInteger('user_id');
            $t->string('cle', 120);
            $t->dateTime('lue_le');
            $t->primary(['user_id', 'cle'], 'pk_039_lues');
            $t->foreign('user_id', 'fk_039_lues_user')->references('id')->on('users');
        });

        Schema::create('notifications_envoyees_039', static function (Blueprint $t): void {
            $t->unsignedInteger('user_id');
            $t->string('cle', 120);
            $t->enum('canal', ['email'])->default('email');
            $t->dateTime('envoye_le');
            $t->primary(['user_id', 'cle', 'canal'], 'pk_039_envoyees');
            $t->foreign('user_id', 'fk_039_envoyees_user')->references('id')->on('users');
        });

        Schema::create('preferences_notifications_039', static function (Blueprint $t): void {
            $t->unsignedInteger('user_id')->primary();
            $t->boolean('email_actif')->default(false);
            $t->unsignedTinyInteger('niveau_email')->default(2);
            $t->timestamp('updated_at')->nullable();
            $t->foreign('user_id', 'fk_039_preferences_user')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE preferences_notifications_039 ADD CONSTRAINT chk_039_preferences CHECK (niveau_email BETWEEN 1 AND 3)');
    }

    public function down(): void
    {
        Schema::dropIfExists('preferences_notifications_039');
        Schema::dropIfExists('notifications_envoyees_039');
        Schema::dropIfExists('notifications_lues_039');
    }
};
