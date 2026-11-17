{{-- Danh sách thẻ của một người dùng (mở khi bấm "số thẻ"). $list: Collection<UserCard>|null --}}
@php $canViewPolicies = auth()->user()->can('credit-cards.view'); @endphp
@if ($list === null || $list->isEmpty())
    <p class="text-sm text-gray-500">Không có thẻ.</p>
@else
    <ul class="divide-y divide-gray-100" data-testid="cc-users-card-list">
        @foreach ($list as $card)
            @php $policy = $card->currentPolicy; @endphp
            <li class="flex items-start gap-3 py-2">
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-semibold text-gray-900">{{ $card->name }}</p>
                    <p class="text-xs text-gray-500">{{ $card->bank?->short_name ?: $card->bank?->name ?: '—' }}</p>
                    <p class="mt-1 text-xs text-gray-700" data-testid="cc-users-card-policy">
                        @if ($policy)
                            <span class="text-gray-500">Chính sách:</span>
                            <span class="font-medium">{{ $policy->name }}</span>
                            <span class="text-gray-500 whitespace-nowrap">· bản {{ $policy->version_no }}</span>
                            @if ($policy->template)
                                <span class="text-gray-500">· theo mẫu</span>
                                @if ($canViewPolicies)
                                    <a href="{{ route('admin.credit-card-policies.show', $policy->template_id) }}" class="font-medium text-emerald-700 hover:underline">{{ $policy->template->name }}</a>
                                @else
                                    <span class="font-medium">{{ $policy->template->name }}</span>
                                @endif
                            @else
                                <span class="text-gray-500">· tự tạo</span>
                            @endif
                        @else
                            <span class="inline-block rounded-full bg-amber-50 px-2 py-0.5 font-medium text-amber-700">Chưa gắn chính sách</span>
                        @endif
                    </p>
                </div>
                @if ($card->status !== \App\Models\CreditCard\UserCard::STATUS_ACTIVE)
                    <span class="shrink-0 rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 whitespace-nowrap">Ngừng dùng</span>
                @endif
                <div class="shrink-0 text-right">
                    <p class="text-sm font-semibold text-gray-900 whitespace-nowrap">{{ number_format((int) $card->transactions_count, 0, ',', '.') }} giao dịch</p>
                    <p class="text-xs text-gray-500 whitespace-nowrap">
                        {{ $card->transactions_max_created_at ? 'nhập '.\Illuminate\Support\Carbon::parse($card->transactions_max_created_at)->format('d/m/Y') : 'chưa nhập' }}
                    </p>
                </div>
            </li>
        @endforeach
    </ul>
@endif
