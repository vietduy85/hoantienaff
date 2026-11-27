<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminMessage;
use App\Models\User;
use App\Services\Notifications\AdminMessageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Quản trị → Tiền & người dùng → Gửi tin nhắn (chỉ Admin). */
class AdminMessageController extends Controller
{
    public function __construct(
        private readonly AdminMessageService $messages,
    ) {}

    public function index(): View
    {
        $history = AdminMessage::query()->with('creator:id,name')->latest('id')->paginate(20);

        return view('admin.messages.index', [
            'segments' => AdminMessageService::segments(),
            'segmentCounts' => $this->messages->segmentCounts(),
            'totalUsers' => User::query()->whereNull('closed_at')->count(),
            'history' => $history,
            'readCounts' => $this->messages->readCounts($history->items()),
        ]);
    }

    /** Ô tìm người nhận: theo tên, email, username hoặc ID. */
    public function searchUsers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2 && ! ctype_digit($q)) {
            return response()->json(['users' => []]);
        }

        $like = '%'.addcslashes($q, '%_\\').'%';
        $users = User::query()
            ->whereNull('closed_at')
            ->where(fn ($w) => $w->where('name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('username', 'like', $like)
                ->when(ctype_digit($q), fn ($x) => $x->orWhere('id', (int) $q)))
            ->orderBy('id')
            ->limit(10)
            ->get(['id', 'name', 'email', 'username']);

        return response()->json(['users' => $users->map(fn (User $u) => [
            'id' => $u->id,
            'name' => (string) $u->name,
            'sub' => trim(($u->username ? '@'.$u->username.' · ' : '').(string) $u->email, ' ·'),
        ])->values()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        $ids = $this->messages->recipientIds($data['audience'], $data['segment'] ?? null, $data['user_ids'] ?? []);

        if ($ids->isEmpty()) {
            return back()->withInput()->withErrors(['audience' => 'Không có người nhận nào phù hợp.']);
        }

        $message = AdminMessage::create([
            'title' => $data['title'],
            'body' => $data['body'] ?? null,
            'url' => $data['url'] ?? null,
            'icon' => $data['icon'] ?? null,
            'audience' => $data['audience'],
            'segment' => $data['audience'] === AdminMessage::AUDIENCE_SEGMENT ? $data['segment'] : null,
            'recipient_ids' => $data['audience'] === AdminMessage::AUDIENCE_USERS ? $ids->all() : null,
            'recipient_count' => $ids->count(),
            'push' => (bool) ($data['push'] ?? false),
            'created_by' => $request->user()->id,
        ]);

        $this->messages->deliver($message, $ids);

        $text = 'Đã gửi tin tới '.number_format($ids->count(), 0, ',', '.').' người.';
        if ($message->push) {
            $text .= ' Đã đẩy tới '.$message->push_sent.' thiết bị.';
        }

        return redirect()->route('admin.messages.index')->with('success', $text);
    }

    /** Gửi thử vào chuông của chính Admin (không lưu lịch sử, không gửi ai khác). */
    public function test(Request $request): RedirectResponse
    {
        $data = $this->validated($request, forTest: true);
        $draft = new AdminMessage([
            'title' => $data['title'],
            'body' => $data['body'] ?? null,
            'url' => $data['url'] ?? null,
            'icon' => $data['icon'] ?? null,
            'push' => (bool) ($data['push'] ?? false),
        ]);

        $sent = $this->messages->sendTest($draft, $request->user());

        $text = 'Đã gửi thử vào chuông của bạn.';
        if ($draft->push) {
            $text .= $sent > 0 ? ' Đã đẩy tới '.$sent.' thiết bị của bạn.' : ' Thiết bị của bạn chưa bật thông báo nên không đẩy được.';
        }

        return back()->withInput()->with('success', $text);
    }

    public function revoke(AdminMessage $message): RedirectResponse
    {
        if ($message->isRevoked()) {
            return back();
        }

        $removed = $this->messages->revoke($message);

        return redirect()->route('admin.messages.index')
            ->with('success', 'Đã thu hồi tin "'.$message->title.'" khỏi chuông của '.$removed.' người.');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $forTest = false): array
    {
        $rules = [
            'title' => ['required', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:1000'],
            // Chỉ link trong app ("/...") hoặc http(s) — chặn javascript:, data:…
            'url' => ['nullable', 'string', 'max:500', 'regex:#^(/(?!/)|https?://)#i'],
            'icon' => ['nullable', 'string', 'max:8'],
            'push' => ['nullable', 'boolean'],
        ];

        if (! $forTest) {
            $rules += [
                'audience' => ['required', Rule::in([AdminMessage::AUDIENCE_ALL, AdminMessage::AUDIENCE_SEGMENT, AdminMessage::AUDIENCE_USERS])],
                'segment' => ['nullable', 'required_if:audience,'.AdminMessage::AUDIENCE_SEGMENT, Rule::in(array_keys(AdminMessageService::segments()))],
                'user_ids' => ['nullable', 'required_if:audience,'.AdminMessage::AUDIENCE_USERS, 'array', 'max:500'],
                'user_ids.*' => ['integer', 'min:1'],
            ];
        }

        return $request->validate($rules, [
            'url.regex' => 'Link phải bắt đầu bằng "/" (trang trong web) hoặc http(s)://',
            'segment.required_if' => 'Chọn một nhóm người nhận.',
            'user_ids.required_if' => 'Chọn ít nhất một người nhận.',
        ], [
            'title' => 'tiêu đề',
            'body' => 'nội dung',
            'url' => 'link',
        ]);
    }
}
