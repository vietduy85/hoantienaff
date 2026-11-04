{{--
    "Sắp đến hạn thanh toán" — sao kê KỲ VỪA KẾT THÚC chưa trả và đã vào cửa sổ
    nhắc (cảnh báo do `CreditCardStatementService::paymentState()` quyết định).

    PC: bảng; mobile: danh sách gọn. "Đánh dấu đã trả" gọi endpoint theo KỲ
    (`statements.payment.update-period`, tạo dòng sao kê nếu chưa có) rồi tải lại
    dữ liệu từ API Tổng quan — dòng tự biến mất, tổng tiền tự cập nhật.

    Dư nợ sao kê = chi tiêu thực tế − hoàn/thưởng của kỳ (nhập ở Sao kê).
    Thanh toán tối thiểu: số in trên sao kê ngân hàng, người dùng nhập ở Sao kê;
    chưa nhập ⇒ "—" (không tự tính).
--}}
@props(['due'])
@if ($due['count'] > 0)
    <section class="panel" aria-labelledby="due-h" style="overflow:hidden" data-testid="overview-due">
        <div class="due-head">
            <div class="due-title">
                <div style="display:flex;align-items:center;gap:10px">
                    <span class="kpi-icon" style="background:#FFFAEB;color:#B54708"><x-credit-card.icon name="clock" :size="16" /></span>
                    <h2 id="due-h">Sắp đến hạn thanh toán</h2>
                    <span class="pill pill-warn" x-text="ov.due.count + ' thẻ'">{{ $due['count'] }} thẻ</span>
                </div>
            </div>
            <div class="due-head-right">
                <a href="{{ route('credit-cards.statements') }}" class="link nowrap" style="font-weight:600">Xem ở Sao kê</a>
                <div class="due-total">
                    <div class="label">Tổng dư nợ cần thanh toán</div>
                    <div class="value num nowrap" data-testid="overview-due-total" x-text="ccMoneyVnd(ov.due.total_balance)"><x-credit-card.money :value="$due['total_balance']" /></div>
                </div>
            </div>
        </div>

        <p class="notice" style="margin:12px 20px 0" x-show="dueError" x-cloak x-text="dueError"></p>

        <div class="table-wrap">
            <table class="due-table">
                <thead>
                    <tr>
                        <th scope="col">Thẻ</th>
                        <th scope="col">Hạn thanh toán</th>
                        <th scope="col" class="right">Dư nợ sao kê</th>
                        <th scope="col" class="right">Tối thiểu</th>
                        <th scope="col">Trạng thái</th>
                        <th scope="col" class="right">Thao tác</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($due['items'] as $item)
                        <tr data-testid="overview-due-row" data-card-id="{{ $item['card_id'] }}" x-show="isDueOpen({{ $item['card_id'] }})">
                            <td>
                                <div class="card-cell">
                                    <span class="chip-color" style="width:40px;height:28px;background:{{ $item['color'] }}"></span>
                                    <div>
                                        <div class="name">{{ $item['name'] }}</div>
                                        <div class="sub num">Kỳ {{ $item['cycle_label'] }}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="num nowrap">{{ $item['due_label'] }}</td>
                            <td class="right num nowrap" style="font-weight:700">
                                @if ($item['data_entered'])
                                    <x-credit-card.money :value="$item['closing_balance']" />
                                @else
                                    <a href="{{ route('credit-cards.statements') }}" class="link" style="font-weight:500">Chưa nhập</a>
                                @endif
                            </td>
                            <td class="right num nowrap muted">
                                @if ($item['minimum_payment'] !== null)
                                    <x-credit-card.money :value="$item['minimum_payment']" />
                                @else
                                    <span title="Nhập số tối thiểu theo sao kê ở trang Sao kê">—</span>
                                @endif
                            </td>
                            <td><span @class(['pill', 'pill-danger' => $item['pill_tone'] === 'danger', 'pill-warn' => $item['pill_tone'] !== 'danger'])>{{ $item['pill_label'] }}</span></td>
                            <td class="right nowrap">
                                <button type="button" class="btn" style="height:36px;font-size:13px"
                                        data-testid="overview-due-mark-paid"
                                        :disabled="dueBusy === {{ $item['card_id'] }}"
                                        @click="markPaid(@js(['card_id' => $item['card_id'], 'url' => $item['mark_paid_url'], 'period_start' => $item['period_start']]))">
                                    <span x-text="dueBusy === {{ $item['card_id'] }} ? 'Đang lưu…' : 'Đánh dấu đã trả'">Đánh dấu đã trả</span>
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="due-list">
            @foreach ($due['items'] as $item)
                <div class="due-item" x-show="isDueOpen({{ $item['card_id'] }})">
                    <span class="chip-color" style="width:36px;height:26px;background:{{ $item['color'] }}"></span>
                    <div class="info">
                        <div class="name">{{ $item['name'] }}</div>
                        <div class="sub num">Hạn {{ $item['due_short'] }} · Kỳ {{ $item['cycle_label'] }}</div>
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:4px">
                            <span @class(['pill', 'pill-danger' => $item['pill_tone'] === 'danger', 'pill-warn' => $item['pill_tone'] !== 'danger'])>{{ $item['pill_label'] }}</span>
                            <span class="amt num nowrap">
                                @if ($item['data_entered'])
                                    <x-credit-card.money :value="$item['closing_balance']" />
                                @else
                                    <span class="muted" style="font-size:13px;font-weight:500">Chưa nhập sao kê</span>
                                @endif
                            </span>
                        </div>
                        <div class="min">
                            Tối thiểu
                            @if ($item['minimum_payment'] !== null)
                                <x-credit-card.money :value="$item['minimum_payment']" />
                            @else
                                —
                            @endif
                        </div>
                    </div>
                    <button type="button" class="icon-btn" style="border-color:var(--input);color:var(--accent)"
                            aria-label="Đánh dấu đã thanh toán {{ $item['name'] }}"
                            :disabled="dueBusy === {{ $item['card_id'] }}"
                            @click="markPaid(@js(['card_id' => $item['card_id'], 'url' => $item['mark_paid_url'], 'period_start' => $item['period_start']]))">
                        <x-credit-card.icon name="check" :size="20" />
                    </button>
                </div>
            @endforeach
        </div>

        <div class="empty" x-show="ov.due.count === 0" x-cloak>Đã xử lý hết các khoản sắp đến hạn trong danh sách này.</div>
        <a href="{{ route('credit-cards.statements') }}" class="due-all">Xem tất cả ở Sao kê</a>
    </section>
@endif
