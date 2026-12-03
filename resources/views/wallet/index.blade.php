<x-app-layout>
    <x-slot name="header">
        <div class="flex items-center gap-3">
            <a href="{{ route('dashboard') }}" class="shrink-0">
                <svg class="w-6 h-6 text-gray-600" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5"/>
                </svg>
            </a>
            <h2 class="font-bold text-2xl text-gray-800 leading-tight tracking-tight">
                {{ __('Ví tiền') }}
            </h2>
        </div>
    </x-slot>

    @php
        $maskedAccount = $accountNumber ? '•••• ' . substr($accountNumber, -4) : '';

        // Nhóm giao dịch theo ngày (Hôm nay / Hôm qua / d/m/Y), giữ thứ tự mới nhất trước.
        $txGroups = $transactions->groupBy(function ($tx) {
            $at = $tx->completed_at ?? $tx->created_at;

            return $at->isToday() ? 'Hôm nay' : ($at->isYesterday() ? 'Hôm qua' : $at->format('d/m/Y'));
        });

        $txStatus = function ($tx): array {
            return match (true) {
                $tx->type === 'withdraw' && $tx->status === 'completed' => ['Đã thanh toán', 'text-emerald-600'],
                $tx->status === 'completed' => [$tx->direction === 'credit' ? 'Đã cộng' : 'Đã trừ', 'text-emerald-600'],
                $tx->status === 'pending' => ['Đang chờ xử lý', 'text-amber-600'],
                $tx->status === 'cancelled' => ['Đã từ chối', 'text-gray-400'],
                $tx->status === 'failed' => ['Thất bại', 'text-red-600'],
                default => [$tx->status, 'text-gray-500'],
            };
        };
    @endphp

    <div class="min-h-screen bg-gradient-to-b from-emerald-50 to-white"
         x-data="{
            showWithdraw: {{ (request()->boolean('rut') && $hasBankInfo) ? 'true' : 'false' }},
            loading: false,
            rawAmount: '',
            minWithdraw: 10000,
            maxWithdraw: {{ (int) $available }},
            formatAmount(val) {
                return val ? parseInt(val).toLocaleString('de-DE') : '';
            },
            setAmount(val) {
                this.rawAmount = String(val);
            },
            get numAmount() {
                return parseInt(this.rawAmount) || 0;
            },
            get canSubmit() {
                return this.numAmount >= this.minWithdraw && this.numAmount <= this.maxWithdraw;
            },
            get displayAmount() {
                return this.formatAmount(this.rawAmount);
            }
         }">

        <div class="max-w-lg lg:max-w-7xl mx-auto px-4 lg:px-8 py-4 lg:py-6 space-y-3 lg:space-y-5">
            <x-wallet-tabs />

            @if (session('success'))
                <div class="bg-emerald-50 border border-emerald-200 rounded-xl px-4 py-3 text-sm text-emerald-700">
                    {{ session('success') }}
                </div>
            @endif

            <div class="space-y-3 lg:space-y-0 lg:grid lg:grid-cols-[minmax(0,380px)_minmax(0,1fr)] lg:gap-6 lg:items-start">
                {{-- Cột trái: số dư + tài khoản nhận tiền --}}
                <div class="space-y-3 lg:sticky lg:top-6">
                    <div class="relative overflow-hidden rounded-2xl bg-gradient-to-br from-emerald-500 to-emerald-700 text-white shadow-sm p-5 space-y-4" data-testid="wallet-balance-card">
                        <div class="pointer-events-none absolute -right-12 -top-16 w-44 h-44 rounded-full bg-white/10" aria-hidden="true"></div>

                        <div class="relative space-y-1">
                            <div class="text-sm text-emerald-50/90">Số dư khả dụng</div>
                            <div class="font-extrabold text-[2rem] leading-tight tracking-tight tabular-nums">
                                {{ number_format(floor($available), 0, ',', '.') }}<span class="text-lg font-bold ml-0.5">đ</span>
                            </div>
                        </div>

                        <div class="relative grid grid-cols-2 gap-2.5">
                            <div class="rounded-xl bg-white/15 px-3 py-2.5">
                                <div class="text-[15px] font-bold tabular-nums text-amber-100">{{ number_format(floor($pending), 0, ',', '.') }}đ</div>
                                <div class="text-xs text-emerald-50/80">Tiền đang chờ về</div>
                            </div>
                            <div class="rounded-xl bg-white/15 px-3 py-2.5">
                                <div class="text-[15px] font-bold tabular-nums">{{ number_format(floor($paid), 0, ',', '.') }}đ</div>
                                <div class="text-xs text-emerald-50/80">Tổng đã thanh toán</div>
                            </div>
                        </div>

                        @if ($hasBankInfo)
                            <button type="button" @click="showWithdraw = true" data-track="wallet_withdraw_click"
                                    class="relative w-full h-12 inline-flex items-center justify-center gap-2 rounded-xl bg-white text-emerald-700 font-bold text-sm shadow-sm hover:bg-emerald-50 active:bg-emerald-100 transition-colors">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 19V5m0 0l-6 6m6-6l6 6"/></svg>
                                Rút tiền
                            </button>
                        @else
                            <a href="{{ route('profile.edit') }}"
                               class="relative w-full h-12 inline-flex items-center justify-center rounded-xl bg-white text-emerald-700 font-bold text-sm shadow-sm hover:bg-emerald-50 transition-colors">
                                Cập nhật hồ sơ
                            </a>
                        @endif
                    </div>

                    @if ($hasBankInfo)
                        <div class="bg-white rounded-xl shadow-sm border border-gray-100 px-4 py-3 flex items-center gap-3">
                            <div class="w-10 h-10 shrink-0 rounded-xl bg-emerald-50 text-emerald-600 grid place-items-center">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10h18M5 10v8m4-8v8m6-8v8m4-8v8M3 21h18M12 3l9 5H3l9-5z"/></svg>
                            </div>
                            <div class="min-w-0 flex-1">
                                <div class="text-sm font-semibold text-gray-800 truncate">{{ $bankName }}</div>
                                <div class="text-xs text-gray-500 truncate"><span class="font-mono">{{ $maskedAccount }}</span> · {{ $accountName }}</div>
                            </div>
                            <a href="{{ route('profile.edit') }}" class="shrink-0 text-xs font-semibold text-emerald-600 hover:underline">Đổi thông tin</a>
                        </div>
                    @else
                        <div class="bg-amber-50 border border-amber-200 rounded-xl px-4 py-3 space-y-1">
                            <p class="text-sm font-semibold text-amber-800">Chưa có tài khoản nhận tiền</p>
                            <p class="text-sm text-amber-700 leading-relaxed">
                                Bạn cần cập nhật thông tin ngân hàng trong Hồ sơ để có thể gửi yêu cầu rút tiền.
                            </p>
                        </div>
                    @endif

                    <p class="hidden lg:block text-xs text-gray-400 leading-relaxed px-1">
                        Tiền hoàn của đơn được cộng vào số dư khả dụng khi sàn xác nhận đơn hoàn thành. Rút tối thiểu 10.000đ.
                    </p>
                </div>

                {{-- Cột phải: lịch sử giao dịch --}}
                <div class="bg-white rounded-xl shadow-sm border border-gray-100" data-testid="wallet-transactions">
                    <div class="flex items-center justify-between px-4 lg:px-5 pt-4 pb-2">
                        <h3 class="text-sm font-semibold text-gray-700">Lịch sử giao dịch</h3>
                        <span class="text-xs text-gray-400">20 giao dịch gần nhất</span>
                    </div>

                    {{-- Tiêu đề cột (chỉ PC) --}}
                    <div class="hidden lg:grid grid-cols-[minmax(0,1fr)_140px_110px_110px] gap-4 px-5 py-2 border-y border-gray-100 bg-gray-50/60 text-[11px] font-semibold uppercase tracking-wide text-gray-400">
                        <span>Giao dịch</span>
                        <span>Mã GD</span>
                        <span>Trạng thái</span>
                        <span class="text-right">Số tiền</span>
                    </div>

                    @forelse ($txGroups as $day => $group)
                        <div class="px-4 lg:px-5 pt-3 pb-1 text-xs font-semibold text-gray-400">{{ $day }}</div>
                        <div class="divide-y divide-gray-50">
                            @foreach ($group as $tx)
                                @php
                                    [$stLabel, $stClass] = $txStatus($tx);
                                    $isCredit = $tx->direction === 'credit';
                                    $at = $tx->completed_at ?? $tx->created_at;
                                    $iconClass = match ($tx->type) {
                                        'cashback', 'referral', 'bonus', 'promotion' => 'bg-emerald-50 text-emerald-600',
                                        'withdraw' => 'bg-sky-50 text-sky-600',
                                        'refund' => 'bg-orange-50 text-orange-600',
                                        default => 'bg-gray-100 text-gray-500',
                                    };
                                @endphp
                                <div class="flex items-center gap-3 px-4 lg:px-5 py-3 lg:grid lg:grid-cols-[minmax(0,1fr)_140px_110px_110px] lg:gap-4" data-testid="wallet-tx-row">
                                    <div class="flex items-center gap-3 min-w-0 flex-1">
                                        <div class="w-9 h-9 shrink-0 rounded-full grid place-items-center {{ $iconClass }}">
                                            @if ($tx->type === 'withdraw')
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 19V5m0 0l-6 6m6-6l6 6"/></svg>
                                            @elseif ($tx->type === 'adjustment')
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" d="M4 7h10m4 0h2M4 17h4m4 0h8M14 5v4m-4 6v4"/></svg>
                                            @elseif ($isCredit)
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14m0 0l-6-6m6 6l6-6"/></svg>
                                            @else
                                                <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2.4" viewBox="0 0 24 24"><path stroke-linecap="round" d="M5 12h14"/></svg>
                                            @endif
                                        </div>
                                        <div class="min-w-0 flex-1">
                                            <div class="text-sm font-semibold text-gray-800 line-clamp-2 break-words" data-testid="tx-description">
                                                @if ($tx->type === 'cashback')
                                                    Tiền hoàn {{ $tx->platform ?: 'đơn hàng' }}
                                                @elseif ($tx->type === 'withdraw')
                                                    Rút tiền về ngân hàng
                                                @elseif ($tx->type === 'adjustment')
                                                    {{ $tx->description ?: 'Điều chỉnh' }}
                                                @elseif (in_array($tx->reference_type, \App\Models\Referral::BONUS_REFERENCE_TYPES, true))
                                                    {{-- Thưởng theo đơn (luật 75% / 25%): mô tả đã ghi rõ ai được gì, đơn thứ mấy. --}}
                                                    {{ $tx->description }}
                                                @elseif ($tx->type === 'refund')
                                                    Thu hồi tiền hoàn (đơn bị hoàn/huỷ)
                                                @elseif ($tx->type === 'referral')
                                                    Thưởng giới thiệu
                                                @else
                                                    {{ $tx->description ?: $tx->type }}
                                                @endif
                                            </div>
                                            <div class="text-xs text-gray-400 truncate">
                                                @if (! empty($tx->metadata['order_id']))
                                                    Đơn {{ $tx->metadata['order_id'] }} ·
                                                @elseif (! empty($tx->metadata['withdraw_running_no']))
                                                    {{ $tx->metadata['withdraw_running_no'] }} ·
                                                @endif
                                                {{ $at->format('H:i') }}<span class="lg:hidden"> · {{ $tx->running_no }}</span>
                                            </div>
                                            @if ($tx->type === 'withdraw' && $tx->status === 'cancelled' && ! empty($tx->metadata['reject_reason']))
                                                <div class="text-xs text-red-500 mt-0.5">Lý do: {{ $tx->metadata['reject_reason'] }}</div>
                                            @endif
                                        </div>
                                    </div>

                                    <div class="hidden lg:block font-mono text-xs text-gray-500 truncate">{{ $tx->running_no }}</div>
                                    <div class="hidden lg:block text-xs font-semibold {{ $stClass }}">{{ $stLabel }}</div>

                                    <div class="shrink-0 text-right">
                                        <div class="text-sm font-bold tabular-nums whitespace-nowrap {{ $isCredit ? 'text-emerald-600' : 'text-gray-800' }} {{ in_array($tx->status, ['cancelled', 'failed'], true) ? 'line-through opacity-60' : '' }}">
                                            {{ $isCredit ? '+' : '-' }}{{ number_format($tx->amount, 0, ',', '.') }}đ
                                        </div>
                                        <div class="lg:hidden text-[11px] font-semibold {{ $stClass }}">{{ $stLabel }}</div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @empty
                        <div class="px-5 py-10 text-center text-sm text-gray-400">
                            Chưa có giao dịch nào
                        </div>
                    @endforelse
                    <div class="h-2"></div>
                </div>
            </div>
        </div>

        {{-- Form rút tiền: bottom sheet trên mobile, hộp giữa màn hình trên PC --}}
        <div x-cloak
             x-show="showWithdraw"
             x-transition:enter="transition ease-out duration-300"
             x-transition:enter-start="opacity-0 translate-y-8"
             x-transition:enter-end="opacity-100 translate-y-0"
             x-transition:leave="transition ease-in duration-200"
             x-transition:leave-start="opacity-100 translate-y-0"
             x-transition:leave-end="opacity-0 translate-y-8"
             @keydown.escape.window="showWithdraw = false"
             class="fixed inset-0 z-50 flex items-end lg:items-center lg:justify-center">
            <div class="absolute inset-0 bg-black/40" @click="showWithdraw = false"></div>

            <form method="POST" action="{{ route('wallet.withdraw') }}"
                  @submit="if (!canSubmit) $event.preventDefault(); loading = true"
                  class="relative w-full lg:max-w-md bg-white rounded-t-2xl lg:rounded-2xl shadow-2xl px-5 pt-6 pb-8 lg:pb-6 space-y-5 max-h-[85vh] overflow-y-auto"
                  style="padding-bottom: calc(2rem + env(safe-area-inset-bottom, 0px));">
                @csrf
                <input type="hidden" name="amount" :value="rawAmount">

                <div class="flex items-center justify-between">
                    <h3 class="text-lg font-bold text-gray-800">Rút tiền</h3>
                    <button @click="showWithdraw = false" type="button" class="text-gray-400 hover:text-gray-600 p-1" aria-label="Đóng">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </button>
                </div>

                @if ($errors->any())
                    <div class="bg-red-50 border border-red-200 rounded-xl p-3.5">
                        <ul class="list-disc list-inside text-sm text-red-600 space-y-1">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="flex items-end justify-between rounded-xl bg-emerald-50 px-4 py-3">
                    <div>
                        <div class="text-xs text-emerald-700/80">Số dư khả dụng</div>
                        <div class="text-xl font-extrabold text-emerald-600 tabular-nums">{{ number_format(floor($available), 0, ',', '.') }}đ</div>
                    </div>
                    <div class="text-xs text-gray-500">Rút tối thiểu <span class="font-semibold text-gray-700">10.000đ</span></div>
                </div>

                @if ($hasBankInfo)
                    <div class="rounded-xl border border-gray-100 px-4 py-3 text-sm">
                        <div class="text-xs text-gray-400 mb-0.5">Nhận tiền vào</div>
                        <div class="font-semibold text-gray-800">{{ $bankName }} <span class="font-mono font-normal text-gray-500">{{ $maskedAccount }}</span></div>
                        <div class="text-gray-500">{{ $accountName }}</div>
                    </div>
                @endif

                <div>
                    <label for="withdraw-amount" class="block text-sm font-medium text-gray-700 mb-1.5">Số tiền rút</label>
                    <div class="relative">
                        <input id="withdraw-amount" type="text" inputmode="numeric"
                               :value="displayAmount"
                               @input="rawAmount = $event.target.value.replace(/[^0-9]/g, '')"
                               class="w-full h-12 pl-4 pr-12 rounded-xl border border-gray-200 bg-white text-lg font-semibold text-gray-800 focus:border-emerald-400 focus:ring-2 focus:ring-emerald-100 transition-shadow shadow-sm"
                               placeholder="0">
                        <span class="absolute right-4 top-1/2 -translate-y-1/2 text-gray-400 font-medium">đ</span>
                    </div>
                </div>

                <div class="grid grid-cols-4 gap-2">
                    @foreach ([100000 => '100.000', 200000 => '200.000', 500000 => '500.000'] as $chipValue => $chipLabel)
                        <button @click="setAmount({{ $chipValue }})" type="button"
                                :class="numAmount === {{ $chipValue }} ? 'bg-emerald-50 border-emerald-300 text-emerald-700' : 'bg-white border-gray-200 text-gray-700'"
                                class="h-10 rounded-xl border text-sm font-medium transition-colors">
                            {{ $chipLabel }}
                        </button>
                    @endforeach
                    <button @click="setAmount(maxWithdraw)" type="button"
                            :class="numAmount === maxWithdraw && maxWithdraw > 0 ? 'bg-emerald-50 border-emerald-300 text-emerald-700' : 'bg-white border-gray-200 text-gray-700'"
                            class="h-10 rounded-xl border text-sm font-medium transition-colors">
                        Tất cả
                    </button>
                </div>

                <p class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-xl px-3.5 py-3 leading-relaxed">
                    Yêu cầu rút tiền sẽ được Admin kiểm tra. Số dư chỉ giảm khi yêu cầu được thanh toán.
                </p>

                <div class="grid grid-cols-2 gap-3">
                    <button @click="showWithdraw = false" type="button"
                            class="h-12 bg-gray-100 hover:bg-gray-200 active:bg-gray-300 text-gray-700 font-semibold text-sm rounded-xl transition-colors">
                        Hủy
                    </button>
                    <button type="submit" :disabled="!canSubmit || loading"
                            :class="canSubmit && !loading
                                ? 'bg-emerald-500 hover:bg-emerald-600 active:bg-emerald-700 shadow-sm'
                                : 'bg-gray-200 cursor-not-allowed'"
                            class="h-12 text-white font-semibold text-sm rounded-xl transition-colors">
                        <span x-show="!loading">Xác nhận</span>
                        <span x-show="loading">Đang gửi...</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
