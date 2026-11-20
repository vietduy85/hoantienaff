{{--
    Trang tổng quan Module Thẻ tín dụng — /thetindung

    Giao diện theo bản thiết kế "Tổng quan thẻ tín dụng" (bố cục, biến màu, mốc
    900px — style ở `resources/css/credit-card-ui.css`). Dữ liệu thay cho object
    `DATA` của bản thiết kế là `$overviewData`, dựng bởi
    `CreditCardOverviewPageService` — cùng hàm với API `GET /thetindung/api/tong-quan`.

    Component (resources/views/components/credit-card/overview/):
      page-head · kpis (PC) · hero (mobile) · due-panel · cards-toolbar · card ·
      transaction-form

    Trang KHÔNG tính cashback/quota/kỳ: mọi số đến từ server, Blade chỉ trình bày.
    Thêm thẻ vẫn chỉ ở Quản lý thẻ (nút "Thêm thẻ" ở đầu trang là link sang đó).
--}}
<x-credit-card.layout
    title="Thẻ tín dụng"
    subtitle="Quản lý và theo dõi các thẻ tín dụng của bạn"
    active="index">

    @php
        // State cho Alpine. Tiền gửi dạng CHUỖI để không mất chính xác qua JSON.
        // `cards` chỉ gồm thẻ CÒN NHẬN GIAO DỊCH (ô chọn của form); lưới thẻ dùng
        // `$overviewData['cards']` nên vẫn hiện thẻ đã đóng.
        $overviewState = [
            'summary' => [
                'total_cards' => (int) $summary['total_cards'],
                'total_credit_limit' => $summary['total_credit_limit'],
                'total_spend' => $summary['total_spend'],
                'expected_cashback' => $summary['expected_cashback'],
            ],
            'cards' => $transactionCards->map(fn ($card) => [
                'id' => (int) $card->id,
                'name' => $card->name ?: 'Thẻ tín dụng',
                'bank' => $card->bank?->name,
                // CHỈ 4 số cuối — module không lưu số thẻ đầy đủ ở đâu cả.
                'last4' => $card->card_number_last4,
                'period_start' => $periodBounds[$card->id]['start'] ?? null,
                'period_end' => $periodBounds[$card->id]['end'] ?? null,
            ])->values()->all(),
            'card_metrics' => $cardMetrics,
            'categories' => $transactionCategories,
            'today' => $today,
            // URL lấy từ `route()` chứ KHÔNG gõ tay trong JS.
            'store_url' => route('credit-cards.api.transactions.store'),
            // Nhập bằng giọng nói / ảnh: nút chỉ hiện khi server đã có key AI.
            'ai_enabled' => filled(config('services.gemini.api_key')),
            'ai_extract_url' => route('credit-cards.api.transactions.ai-extract'),
            'ai_cost_ack_url' => route('credit-cards.api.transactions.ai-cost-ack'),
            'ai_daily' => $aiDaily,
            'summary_url' => route('credit-cards.api.cards.index'),
            'overview' => $overviewData,
            'overview_url' => $overviewApiUrl,
        ];

        // Ô chọn TÌM KIẾM ĐƯỢC của form (thẻ + danh mục).
        $cardOptions = $transactionCards->map(fn ($card): array => [
            'id' => (int) $card->id,
            'label' => $card->name ?: 'Thẻ tín dụng',
            // Phụ: ngân hàng + 4 số cuối để phân biệt hai thẻ cùng tên.
            'sublabel' => collect([
                $card->bank?->name,
                $card->card_number_last4 ? '•••• '.$card->card_number_last4 : null,
            ])->filter()->implode(' · '),
            // Ô màu thẻ (cùng màu với Tổng quan) hiện đầu dòng trong ô chọn.
            'color' => \App\Support\CreditCard\CardColor::for($card),
        ])->values()->all();

        $categoryOptions = collect($transactionCategories)->map(fn (array $category): array => [
            'id' => $category['id'],
            'label' => $category['name'],
            'sublabel' => $category['scope'] === 'user' ? 'Của tôi' : 'Hệ thống',
            'icon' => $category['icon'] ?? null,
        ])->values()->all();

        // Ô "Điều kiện hoàn tiền đặc biệt" chỉ có khi ít nhất một thẻ có khối thật.
        $hasAnySpendQualification = collect($overviewData['cards'])->contains(
            fn (array $card): bool => $card['special'] !== null
        );
    @endphp

    <div x-data="creditCardOverview(@js($overviewState))" style="display:contents"
         @cc-open-transaction.window="if (cards.length > 0) openForm(); else window.location.href = @js(route('credit-cards.manage'))"
         x-init="openFormFromUrl()">

        <x-credit-card.overview.page-head :updated="$overviewData['updated_label']" />
        <x-credit-card.overview.kpis :summary="$overviewData['summary']" />
        <x-credit-card.overview.hero :summary="$overviewData['summary']" />

        {{-- "Nhập giao dịch" (mobile < 900px; PC dùng nút ở sidebar): CỐ ĐỊNH ở đầu trang, không
             nổi theo khi cuộn — dưới từng thẻ đã có nút nhập riêng. Chỉ hiện khi có thẻ nhận
             giao dịch — không có nút chết. `h-14` chỉ là mốc ≥ 44px cho ngón tay; chiều cao
             thật do `.add-top`. --}}
        @if ($transactionCards->isNotEmpty())
            <button type="button"
                    data-testid="add-transaction-button"
                    @click="openForm()"
                    class="btn btn-primary add-top h-14">
                <x-credit-card.icon name="plus" :size="18" />Nhập giao dịch
            </button>
        @endif

        {{-- Thông báo LƯU THÀNH CÔNG nằm NGOÀI màn hình nổi: `submit()` đóng overlay
             rồi mới gán `notice`; để trong form thì thông báo bị giấu theo form. --}}
        <div x-show="notice" x-cloak data-testid="transaction-notice" class="notice">
            <p style="margin:0" x-text="notice"></p>
        </div>

        <x-credit-card.overview.due-panel :due="$overviewData['due']" />

        <section aria-labelledby="cards-h" style="display:flex;flex-direction:column;gap:14px">
            <x-credit-card.overview.cards-toolbar
                :total="count($overviewData['cards'])"
                :tab-counts="$overviewData['tab_counts']"
                :has-qualification="$hasAnySpendQualification"
                :sort-modes="$sortModes"
                :sort-mode="$sortMode"
                :sort-action="$sortAction"
                :sort-storage-key="$sortStorageKey" />

            @if ($userCreditCards->isNotEmpty() && $transactionCards->isEmpty())
                <p class="muted" style="margin:0;font-size:13px">Bạn chưa có thẻ nào để ghi giao dịch.</p>
            @endif

            @if ($userCreditCards->isEmpty())
                <div class="panel empty" style="border-style:dashed">
                    <p style="margin:0">Bạn chưa thêm thẻ tín dụng nào.</p>
                    <a href="{{ route('credit-cards.manage') }}" class="btn btn-primary" style="margin-top:12px">Thêm thẻ ở Quản lý thẻ</a>
                </div>
            @else
                <ul class="card-grid" x-ref="cardList">
                    @foreach ($overviewData['cards'] as $card)
                        <x-credit-card.overview.card :c="$card" />
                    @endforeach
                </ul>

                {{-- Không thẻ nào khớp từ khoá / tab đang chọn. --}}
                <div x-show="(cardQuery.trim() !== '' || cardTab !== 'all') && cardMatchCount === 0"
                     x-cloak
                     data-testid="card-search-empty"
                     class="panel empty" style="border-style:dashed">
                    Không tìm thấy thẻ phù hợp
                </div>

                <div class="more" x-show="hiddenCardCount > 0" x-cloak>
                    <button type="button" class="btn" data-testid="overview-more-cards"
                            @click="cardLimit += ccCardPageSize"
                            x-text="'Xem thêm ' + hiddenCardCount + ' thẻ'">Xem thêm</button>
                </div>
            @endif
        </section>

        <x-credit-card.overview.transaction-form :card-options="$cardOptions" :category-options="$categoryOptions" />
    </div>

    {{-- Popup "Lưu ý" chính sách hoàn tiền (nút cam trên thẻ + form nhập giao dịch). --}}
    <x-credit-card.notice-modal />

    @include('credit-card.partials.overview-js')

</x-credit-card.layout>
