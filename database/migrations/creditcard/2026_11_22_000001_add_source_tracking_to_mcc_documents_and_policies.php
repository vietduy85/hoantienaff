<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trang "Hồ sơ thẻ" (22/11/2026): theo dõi tài liệu nguồn của chính sách.
 *
 * - `credit_card_policy_mcc_documents`: loại tài liệu, ngày ban hành, hiệu lực từ–đến, trạng thái
 *   (đang áp dụng / đã thay thế / tham khảo), link gốc, ngày tra. Mọi cột NULLABLE — tài liệu cũ
 *   giữ nguyên, hiện là "chưa phân loại" cho tới khi quản trị gắn.
 * - `credit_card_policies.source_document_id`: phiên bản chính sách (blueprint) căn cứ vào tài liệu
 *   nào. Không đặt khoá ngoại cứng — xoá tài liệu không được chặn/xoá chính sách; NULL = chưa gắn.
 *
 * Chỉ THÊM cột; down() bỏ đúng các cột này.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    public function up(): void
    {
        Schema::connection($this->connection)->table('credit_card_policy_mcc_documents', function (Blueprint $table): void {
            $table->string('doc_type', 30)->nullable()->after('uploaded_by')->comment('terms|fee|mcc_list|web|other');
            $table->date('issued_at')->nullable()->after('doc_type')->comment('Ngày ban hành');
            $table->date('effective_from')->nullable()->after('issued_at');
            $table->date('effective_to')->nullable()->after('effective_from');
            $table->string('doc_status', 20)->nullable()->after('effective_to')->comment('active|superseded|reference; NULL = chưa phân loại');
            $table->string('source_url', 500)->nullable()->after('doc_status');
            $table->date('checked_at')->nullable()->after('source_url');
        });

        Schema::connection($this->connection)->table('credit_card_policies', function (Blueprint $table): void {
            $table->unsignedBigInteger('source_document_id')->nullable()->after('note')->index();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('credit_card_policies', function (Blueprint $table): void {
            $table->dropIndex(['source_document_id']);
            $table->dropColumn('source_document_id');
        });

        Schema::connection($this->connection)->table('credit_card_policy_mcc_documents', function (Blueprint $table): void {
            $table->dropColumn(['doc_type', 'issued_at', 'effective_from', 'effective_to', 'doc_status', 'source_url', 'checked_at']);
        });
    }
};
