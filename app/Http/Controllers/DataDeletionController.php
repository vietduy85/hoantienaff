<?php

namespace App\Http\Controllers;

use App\Mail\DataDeletionVerifyMail;
use App\Models\DataDeletionRequest;
use App\Services\Social\DataDeletionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Trang công khai /data-deletion (yêu cầu của Meta for Developers): hướng dẫn + form yêu cầu xóa dữ liệu
 * Facebook/Instagram. Controller này KHÔNG xóa gì — chỉ ghi nhận, xác minh email và tra cứu trạng thái.
 */
class DataDeletionController extends Controller
{
    public function show(): View
    {
        return view('data-deletion', [
            'pageTitle' => 'Yêu cầu xóa dữ liệu Facebook & Instagram',
            'pageDescription' => 'Hướng dẫn và biểu mẫu yêu cầu xóa dữ liệu, ngắt kết nối tài khoản Facebook/Instagram tại HoanTienPro.VN.',
            'canonical' => url('data-deletion'),
        ]);
    }

    public function store(Request $request, DataDeletionService $service): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:191'],
            'platform' => ['required', Rule::in(array_keys(DataDeletionRequest::PLATFORMS))],
            'account' => ['required', 'string', 'min:2', 'max:191'],
            'confirm' => ['accepted'],
            'website' => ['nullable', 'max:0'], // honeypot: người thật để trống
        ], [
            'email.required' => 'Vui lòng nhập email liên hệ.',
            'email.email' => 'Email không hợp lệ.',
            'platform.required' => 'Vui lòng chọn nền tảng.',
            'platform.in' => 'Nền tảng không hợp lệ.',
            'account.required' => 'Vui lòng nhập tài khoản cần ngắt kết nối.',
            'account.min' => 'Tài khoản cần ngắt kết nối quá ngắn.',
            'confirm.accepted' => 'Bạn cần xác nhận là chủ sở hữu email/tài khoản này.',
            'website.max' => 'Yêu cầu không hợp lệ.',
        ]);

        // Giới hạn theo email để không bị dùng spam hộp thư của người khác.
        $limitKey = 'data-deletion:'.sha1(mb_strtolower($data['email']));
        if (RateLimiter::tooManyAttempts($limitKey, 3)) {
            return back()->withInput()->withErrors(['email' => 'Email này đã gửi quá nhiều yêu cầu. Vui lòng thử lại sau.']);
        }
        RateLimiter::hit($limitKey, 3600);

        [$deletion, $token] = $service->submit($data['email'], $data['platform'], $data['account']);

        $mailed = true;
        try {
            Mail::to($deletion->email)->send(new DataDeletionVerifyMail(
                $deletion,
                route('data-deletion.verify', ['reference' => $deletion->reference, 'token' => $token]),
            ));
        } catch (Throwable $e) {
            $mailed = false;
            // Không ghi token / URL xác minh vào log.
            Log::warning('[DataDeletion] Gửi email xác minh thất bại', ['request_id' => $deletion->id, 'exception' => $e::class]);
        }

        return redirect()->route('data-deletion.show')->with([
            'submitted_reference' => $deletion->reference,
            'submitted_mailed' => $mailed,
        ]);
    }

    public function verify(string $reference, string $token, DataDeletionService $service): RedirectResponse
    {
        return redirect()->route('data-deletion.show')->with('verify_result', $service->verify($reference, $token));
    }

    public function status(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:20'],
            'status_email' => ['required', 'email:rfc', 'max:191'],
        ], [
            'reference.required' => 'Vui lòng nhập mã yêu cầu.',
            'status_email.required' => 'Vui lòng nhập email đã dùng khi gửi yêu cầu.',
            'status_email.email' => 'Email không hợp lệ.',
        ]);

        $found = DataDeletionRequest::where('reference', strtoupper(trim($data['reference'])))
            ->where('email', mb_strtolower(trim($data['status_email'])))
            ->first();

        // Không phân biệt "sai mã" và "sai email" để không lộ yêu cầu của người khác.
        return back()->withInput()->with('status_result', $found
            ? ['found' => true, 'label' => $found->statusLabel(), 'status' => $found->status, 'updated' => $found->updated_at->format('d/m/Y H:i')]
            : ['found' => false]);
    }
}
