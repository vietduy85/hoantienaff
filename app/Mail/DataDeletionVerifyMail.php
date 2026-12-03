<?php

namespace App\Mail;

use App\Models\DataDeletionRequest;
use App\Services\Social\DataDeletionService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Email chứa liên kết xác minh quyền sở hữu email của người gửi yêu cầu xóa dữ liệu. */
class DataDeletionVerifyMail extends Mailable
{
    public function __construct(public DataDeletionRequest $deletionRequest, public string $verifyUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Xác minh yêu cầu xóa dữ liệu '.$this->deletionRequest->reference.' - HoanTienPro.VN');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.data-deletion-verify', with: ['ttlHours' => DataDeletionService::VERIFY_TTL_HOURS]);
    }
}
