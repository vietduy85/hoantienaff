{{-- Đề xuất từ RCGV chờ admin duyệt (ghi chú mới, hoặc mã mới cho cửa hàng admin quản lý). --}}
@php($isNew = $row->review_status === \App\Models\CreditCard\MccMerchant::REVIEW_PENDING_NEW)
@if (($isNew || $row->pending_note !== null) && ! $row->trashed())
    <div class="mt-2 rounded-xl border border-[#FEDF89] bg-[#FFFAEB] p-3 text-xs text-[#B54708] space-y-2" data-testid="mm-pending">
        @if ($isNew)
            <p><strong>Mã mới từ RCGV — chờ duyệt.</strong> Cửa hàng này do bạn quản lý nên cặp này chưa hiện cho user.</p>
        @else
            <p><strong>RCGV đề xuất ghi chú mới — chờ duyệt:</strong></p>
            <p class="whitespace-pre-line text-[#93370D]">{{ $row->pending_note }}</p>
        @endif
        @can('credit-cards.manage')
            <div class="flex gap-2">
                <form method="POST" action="{{ route('admin.credit-card.mcc-merchants.review', $row) }}">@csrf
                    <input type="hidden" name="action" value="approve">
                    <button class="h-9 px-3 rounded-lg bg-[#B54708] hover:bg-[#93370D] text-white font-semibold">Duyệt</button>
                </form>
                <form method="POST" action="{{ route('admin.credit-card.mcc-merchants.review', $row) }}">@csrf
                    <input type="hidden" name="action" value="reject">
                    <button class="h-9 px-3 rounded-lg border border-[#FEDF89] bg-white hover:bg-[#FEF0C7] font-semibold">Bỏ qua</button>
                </form>
            </div>
        @endcan
    </div>
@endif
