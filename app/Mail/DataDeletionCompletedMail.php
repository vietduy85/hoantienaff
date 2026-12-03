<?php

namespace App\Mail;

use App\Models\DataDeletionRequest;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Email báo kết quả xử lý (đã xử lý xong / từ chối) yêu cầu xóa dữ liệu. */
class DataDeletionCompletedMail extends Mailable
{
    public function __construct(public DataDeletionRequest $deletionRequest) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Kết quả yêu cầu xóa dữ liệu '.$this->deletionRequest->reference.' - HoanTienPro.VN');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.data-deletion-result');
    }
}
