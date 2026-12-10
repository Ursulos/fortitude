<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_mfa_credentials', static function (Blueprint $table): void {
            $table->unsignedInteger('user_id')->primary();
            $table->text('totp_secret_ciphertext');
            $table->dateTime('confirmed_at')->nullable();
            $table->unsignedBigInteger('last_accepted_counter')->nullable();
            $table->timestamps();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('user_mfa_recovery_codes', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->string('code_hash', 255);
            $table->dateTime('used_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['user_id', 'code_hash'], 'uq_mfa_recovery_hash');
            $table->index(['user_id', 'used_at'], 'ix_mfa_recovery_user_used');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('security_events', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id')->nullable();
            $table->unsignedTinyInteger('societe_id')->nullable();
            $table->string('event_type', 70);
            $table->string('outcome', 25);
            $table->char('ip_fingerprint', 64)->nullable();
            $table->json('metadata')->nullable();
            $table->dateTime('happened_at', 6);
            $table->index(['user_id', 'happened_at'], 'ix_security_user_date');
            $table->index(['societe_id', 'happened_at'], 'ix_security_societe_date');
            $table->index(['event_type', 'happened_at'], 'ix_security_type_date');
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('societe_id')->references('id')->on('societes')->nullOnDelete();
        });

        Schema::create('backup_verifications', static function (Blueprint $table): void {
            $table->id();
            $table->dateTime('tested_at');
            $table->unsignedInteger('performed_by')->nullable();
            $table->char('backup_fingerprint', 64);
            $table->boolean('restored_ok');
            $table->string('test_summary', 300)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index('tested_at', 'ix_backup_verified_date');
            $table->foreign('performed_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_verifications');
        Schema::dropIfExists('security_events');
        Schema::dropIfExists('user_mfa_recovery_codes');
        Schema::dropIfExists('user_mfa_credentials');
    }
};
