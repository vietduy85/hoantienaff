<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agent API Gateway — Phase 1. Chỉ TẠO BẢNG MỚI, không đụng bảng đang chạy.
 * Rollback: `migrate:rollback --step=1` (chỉ xóa 4 bảng mới, không mất dữ liệu cũ).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_clients', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('key_id', 64)->unique();
            // sha256(secret) — secret thô chỉ hiển thị một lần lúc tạo.
            $table->string('secret_hash', 64);
            $table->json('scopes');
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('user_channel_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            $table->string('external_id', 100);
            $table->timestamp('verified_at');
            $table->timestamps();

            $table->unique(['channel', 'external_id']);
            $table->index(['user_id', 'channel']);
        });

        Schema::create('agent_otp_challenges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            $table->string('external_id', 100);
            $table->string('otp_hash', 64);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->index(['channel', 'external_id', 'consumed_at']);
        });

        Schema::create('agent_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_client_id')->nullable()->constrained('agent_clients')->nullOnDelete();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action', 60);
            $table->string('channel', 20)->nullable();
            $table->string('external_id', 100)->nullable();
            $table->string('result', 30)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['action', 'created_at']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_audit_logs');
        Schema::dropIfExists('agent_otp_challenges');
        Schema::dropIfExists('user_channel_accounts');
        Schema::dropIfExists('agent_clients');
    }
};
