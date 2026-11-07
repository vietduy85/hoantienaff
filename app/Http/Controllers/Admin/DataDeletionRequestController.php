<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\DataDeletionCompletedMail;
use App\Models\DataDeletionRequest;
use App\Services\Social\DataDeletionService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use Throwable;

/** Admin duyệt và thực hiện yêu cầu xóa dữ liệu Facebook/Instagram (chỉ role Admin). */
class DataDeletionRequestController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->query('status');

        $requests = DataDeletionRequest::query()
            ->when(array_key_exists((string) $status, DataDeletionRequest::STATUSES), fn ($q) => $q->where('status', $status))
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return view('admin.data-deletion.index', ['requests' => $requests, 'status' => $status]);
    }

    public function show(DataDeletionRequest $deletionRequest, DataDeletionService $service): View
    {
        return view('admin.data-deletion.show', [
            'req' => $deletionRequest,
            'matchedUser' => $service->matchedUser($deletionRequest),
            'commentsToScrub' => $service->commentsToScrub($deletionRequest),
            'connections' => $service->connectionInfo($deletionRequest),
        ]);
    }

    public function process(Request $request, DataDeletionRequest $deletionRequest, DataDeletionService $service): RedirectResponse
    {
        $request->validate(['disconnect' => ['nullable', 'boolean']]);

        try {
            $summary = $service->execute($deletionRequest, $request->user(), $request->boolean('disconnect'));
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        $this->notify($deletionRequest->fresh());

        $msg = "Đã xử lý: xóa nội dung {$summary['comments_scrubbed']} comment";
        $msg .= $summary['disconnected'] ? ', ngắt kết nối '.implode(' + ', $summary['disconnected']).'.' : ' (không ngắt kết nối).';
        if ($summary['env_fallback']) {
            $msg .= ' LƯU Ý: token vẫn còn trong file .env — cần xóa thủ công trên máy chủ và thu hồi quyền ứng dụng trong cài đặt Facebook.';
        }

        return redirect()->route('admin.data-deletion.show', $deletionRequest)->with('success', $msg);
    }

    public function reject(Request $request, DataDeletionRequest $deletionRequest, DataDeletionService $service): RedirectResponse
    {
        $data = $request->validate(['admin_note' => ['nullable', 'string', 'max:500']]);

        try {
            $service->reject($deletionRequest, $request->user(), $data['admin_note'] ?? null);
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        $this->notify($deletionRequest->fresh());

        return redirect()->route('admin.data-deletion.show', $deletionRequest)->with('success', 'Đã từ chối yêu cầu.');
    }

    private function notify(DataDeletionRequest $deletion): void
    {
        try {
            Mail::to($deletion->email)->send(new DataDeletionCompletedMail($deletion));
        } catch (Throwable $e) {
            Log::warning('[DataDeletion] Gửi email kết quả thất bại', ['request_id' => $deletion->id, 'exception' => $e::class]);
        }
    }
}
