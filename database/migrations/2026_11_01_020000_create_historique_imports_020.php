<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('historique_imports_020', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedTinyInteger('societe_id');
            $table->unsignedInteger('user_id');
            $table->enum('type', ['clients', 'factures', 'encaissements', 'avoirs']);
            $table->unsignedInteger('nombre');
            $table->char('empreinte_sha256', 64);
            $table->timestamp('created_at');
            $table->index(['societe_id', 'created_at'], 'ix_020_import_societe_date');
            $table->foreign('societe_id', 'fk_020_import_societe')->references('id')->on('societes');
            $table->foreign('user_id', 'fk_020_import_user')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('historique_imports_020');
    }
};
