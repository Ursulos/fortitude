<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('modules_societes_022', function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->string('module', 40);
            $table->boolean('actif')->default(true);
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['societe_id', 'module'], 'uq_modules_societes_022');
            $table->foreign('societe_id')->references('id')->on('societes')->cascadeOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });
        Schema::create('restrictions_roles_modules_022', function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->string('role', 30);
            $table->string('module', 40);
            $table->string('restriction', 10);
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['societe_id', 'role', 'module'], 'uq_restrictions_roles_022');
            $table->foreign('societe_id')->references('id')->on('societes')->cascadeOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restrictions_roles_modules_022');
        Schema::dropIfExists('modules_societes_022');
    }
};
