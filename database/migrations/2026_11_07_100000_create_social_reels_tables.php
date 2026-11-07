<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kho Reels (Facebook Page / Instagram Professional của HoanTien) và lịch sử comment
 * link hoàn tiền lên Reels. Chỉ tạo bảng mới, không đụng bảng cũ.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_reels', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20);
            // ID media theo Graph API (FB: video id, IG: media id). Có sau khi xác minh.
            $table->string('media_id', 64)->nullable();
            $table->string('permalink', 500);
            $table->string('title', 150)->nullable();
            // Từ khoá sản phẩm, cách nhau dấu phẩy. Trống = Reels chung (dùng cho mọi sản phẩm).
            $table->string('keywords', 500)->nullable();
            $table->boolean('is_active')->default(true);
            // Đã xác minh Reels thuộc Page/IG đã kết nối; null = chưa được dùng.
            $table->timestamp('verified_at')->nullable();
            $table->string('verify_error', 500)->nullable();
            $table->unsignedInteger('usage_count')->default(0);
            $table->timestamp('last_comment_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['platform', 'media_id']);
            $table->index(['platform', 'is_active']);
        });

        Schema::create('social_reel_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('social_reel_id')->constrained()->cascadeOnDelete();
            $table->foreignId('link_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->text('message');
            // pending | publishing | published | failed
            $table->string('status', 20)->default('pending');
            $table->string('platform_comment_id', 64)->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            // Mỗi link chỉ comment một lần trên mỗi nền tảng.
            $table->unique(['link_request_id', 'platform']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_reel_comments');
        Schema::dropIfExists('social_reels');
    }
};
