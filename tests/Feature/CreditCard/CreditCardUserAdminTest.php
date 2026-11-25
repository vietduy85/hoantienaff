<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Trang quản trị "Người dùng thẻ tín dụng": số thẻ + số giao dịch của từng người, sắp xếp theo số lượng.
 */
class CreditCardUserAdminTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $admin;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::create(['name' => 'credit-cards.view']);
        Permission::create(['name' => 'users.view']);
        Role::create(['name' => 'Admin'])->givePermissionTo(['credit-cards.view', 'users.view']);
        Role::create(['name' => 'Operator'])->givePermissionTo(['credit-cards.view']);

        $this->admin = User::factory()->create()->assignRole('Admin');
    }

    private function addTransactions(UserCard $card, int $count, string $createdAt = '2026-11-10 09:00:00'): void
    {
        for ($i = 0; $i < $count; $i++) {
            $tx = Transaction::create([
                'user_card_id' => $card->id,
                'amount' => '100000.00',
                'transaction_date' => '2026-11-10',
                'source' => Transaction::SOURCE_MANUAL,
            ]);
            $tx->forceFill(['created_at' => $createdAt])->save();
        }
    }

    /** @return list<int> user_id theo thứ tự hiển thị */
    private function order(array $params = []): array
    {
        $response = $this->actingAs($this->admin)
            ->get(route('admin.credit-card.users.index', $params))
            ->assertOk();

        return collect($response->viewData('rows')->items())->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    #[Test]
    public function only_admins_can_open_the_page_and_see_the_menu_item(): void
    {
        $operator = User::factory()->create()->assignRole('Operator');
        $this->actingAs($operator)->get(route('admin.credit-card.users.index'))->assertForbidden();
        $this->actingAs($operator)->get(route('admin.credit-card-policies.index'))
            ->assertDontSee(route('admin.credit-card.users.index'));

        $this->actingAs($this->admin)->get(route('admin.credit-card.users.index'))
            ->assertOk()
            ->assertSee('Người dùng thẻ tín dụng');
    }

    #[Test]
    public function activity_compares_each_period_with_the_same_elapsed_span_before(): void
    {
        // Thứ Năm 19/11 15:00 ⇒ hôm qua cùng kỳ = 18/11 00:00–15:00; tuần từ thứ Hai 16/11.
        \Illuminate\Support\Carbon::setTestNow('2026-11-19 15:00:00');

        try {
            $ann = User::factory()->create();
            $bob = User::factory()->create();
            $old = $this->makeUserCard($ann->id);
            $old->forceFill(['created_at' => '2026-10-05 10:00:00'])->save(); // tháng trước, cùng kỳ (≤ 19/10 15:00)
            $this->makeUserCard($ann->id)->forceFill(['created_at' => '2026-11-19 09:00:00'])->save(); // không phải người mới
            $this->makeUserCard($bob->id)->forceFill(['created_at' => '2026-11-18 10:00:00'])->save(); // hôm qua, cùng kỳ

            $this->addTransactions($old, 3, '2026-11-19 08:00:00');
            $this->addTransactions($old, 1, '2026-11-18 16:00:00'); // hôm qua nhưng SAU 15:00 ⇒ không tính vào so sánh ngày
            $this->addTransactions($old, 2, '2026-11-10 09:00:00'); // tuần trước, cùng kỳ
            Transaction::where('user_card_id', $old->id)->where('created_at', '2026-11-19 08:00:00')->first()->delete();

            \App\Models\GeminiUsageLog::forceCreate(['user_id' => $ann->id, 'kind' => 'audio', 'feature' => 'card',
                'cost_usd' => 0, 'usd_vnd' => 25000, 'markup' => 1, 'cost_vnd' => 0, 'charge_vnd' => 0, 'created_at' => '2026-11-19 11:00:00']);

            \App\Models\LinkRequest::create(['user_id' => $bob->id, 'original_url' => 'https://shopee.vn/x', 'platform' => 'Shopee', 'status' => 'completed'])->forceFill(['created_at' => '2026-11-18 09:00:00'])->save();

            $activity = $this->actingAs($this->admin)->get(route('admin.credit-card.users.index'))
                ->assertOk()
                ->assertSee('so với cùng kỳ hôm qua')
                ->viewData('activity');

            $pick = fn (string $period) => array_map(fn ($m) => [$m['now'], $m['prev']], $activity[$period]['metrics']);

            $this->assertSame(['users' => [0, 1], 'cards' => [1, 1], 'transactions' => [2, 0], 'ai' => [1, 0], 'links' => [0, 1], 'ai_cost' => [0, 0], 'ai_charged' => [0, 0]], $pick('day'));
            $this->assertSame(['users' => [1, 0], 'cards' => [2, 0], 'transactions' => [3, 2], 'ai' => [1, 0], 'links' => [1, 0], 'ai_cost' => [0, 0], 'ai_charged' => [0, 0]], $pick('week'));
            $this->assertSame(['users' => [1, 1], 'cards' => [2, 1], 'transactions' => [5, 0], 'ai' => [1, 0], 'links' => [1, 0], 'ai_cost' => [0, 0], 'ai_charged' => [0, 0]], $pick('month'));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    #[Test]
    public function active_card_users_are_those_with_card_actions_in_the_last_3_days(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-11-25 10:00:00'); // mốc 3 ngày: 22/11 10:00

        try {
            [$viewer, $txUser, $aiUser, $old, $otherModule, $recalc] = User::factory()->count(6)->create()->all();
            $stamp = fn ($model, string $at) => $model->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

            foreach ([$viewer, $txUser, $aiUser, $old, $otherModule, $recalc] as $u) {
                $stamp($this->makeUserCard($u->id), '2026-11-01 09:00:00');
            }

            // Hệ thống tự tính lại giao dịch/thẻ cũ (chỉ đổi updated_at) ⇒ KHÔNG phải thao tác của người dùng.
            $recalcCard = UserCard::where('user_id', $recalc->id)->first();
            $this->addTransactions($recalcCard, 1, '2026-11-10 09:00:00');
            Transaction::where('user_card_id', $recalcCard->id)->first()->forceFill(['updated_at' => '2026-11-23 09:00:00'])->saveQuietly();
            $recalcCard->forceFill(['updated_at' => '2026-11-23 09:00:00'])->saveQuietly();

            $event = fn (User $u, string $e, string $at) => \App\Models\UsageEvent::create(['user_id' => $u->id, 'event' => $e, 'occurred_at' => $at]);
            $event($viewer, 'cc_view_index', '2026-11-24 08:00:00');          // mở trang thẻ ⇒ tính
            $event($old, 'cc_view_index', '2026-11-21 08:00:00');             // quá 3 ngày ⇒ không
            $event($otherModule, 'wallet_view', '2026-11-24 08:00:00');       // trang khác ⇒ không

            $this->addTransactions(UserCard::where('user_id', $txUser->id)->first(), 1, '2026-11-23 09:00:00'); // nhập giao dịch mới ⇒ tính

            \App\Models\GeminiUsageLog::forceCreate(['user_id' => $aiUser->id, 'kind' => 'image', 'feature' => 'card',
                'cost_usd' => 0, 'usd_vnd' => 25000, 'markup' => 1, 'cost_vnd' => 1, 'charge_vnd' => 1, 'created_at' => '2026-11-25 09:00:00']);
            \App\Models\GeminiUsageLog::forceCreate(['user_id' => $otherModule->id, 'kind' => 'audio', 'feature' => 'cash_book',
                'cost_usd' => 0, 'usd_vnd' => 25000, 'markup' => 1, 'cost_vnd' => 1, 'charge_vnd' => 1, 'created_at' => '2026-11-25 09:00:00']); // Sổ thu chi ⇒ không

            $this->actingAs($this->admin)->get(route('admin.credit-card.users.index'))
                ->assertOk()
                ->assertSee('Thường xuyên (3 ngày)')
                ->assertViewHas('summary', fn ($s) => $s['active_users'] === 3);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    #[Test]
    public function ai_money_per_period_and_user_totals_for_cards_transactions_and_ai(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-11-19 15:00:00');

        try {
            [$ann, $bob, $cy] = User::factory()->count(3)->create()->all();
            $annCard = $this->makeUserCard($ann->id);
            $this->makeUserCard($bob->id); // thêm thẻ nhưng chưa nhập giao dịch
            $cyCard = $this->makeUserCard($cy->id);
            $this->addTransactions($annCard, 2, '2026-11-19 08:00:00');
            $this->addTransactions($cyCard, 1, '2026-11-19 08:00:00');
            Transaction::where('user_card_id', $cyCard->id)->first()->delete(); // chỉ có giao dịch đã xoá ⇒ không tính

            $log = fn (User $u, ?string $feature, string $at, float $cost, ?float $charged) => \App\Models\GeminiUsageLog::forceCreate([
                'user_id' => $u->id, 'kind' => 'image', 'feature' => $feature, 'cost_usd' => 0, 'usd_vnd' => 25000, 'markup' => 1.1,
                'cost_vnd' => $cost, 'charge_vnd' => $cost * 1.1, 'charged_vnd' => $charged, 'created_at' => $at,
            ]);
            $log($ann, 'card', '2026-11-19 10:00:00', 12.4, 14);
            $log($ann, 'card', '2026-11-18 10:00:00', 10.2, null);     // hôm qua cùng kỳ, miễn phí
            $log($bob, 'cash_book', '2026-11-19 11:00:00', 5.3, 6);    // Sổ thu chi: tính tiền, không tính "dùng AI nhập GD thẻ"
            $log($cy, 'card', '2026-11-16 09:00:00', 20.0, 22);        // đầu tuần này

            $response = $this->actingAs($this->admin)->get(route('admin.credit-card.users.index'))
                ->assertOk()
                ->assertSee('Đã nhập giao dịch')
                ->assertSee('Đã dùng AI nhập GD thẻ')
                ->assertSee('Thu phí AI từ ví');

            $summary = $response->viewData('summary');
            $this->assertSame(3, $summary['users']);
            $this->assertSame(1, $summary['tx_users']);
            $this->assertSame(2, $summary['ai_users']);

            $activity = $response->viewData('activity');
            $money = fn (string $p) => [
                $activity[$p]['metrics']['ai_cost']['now'], $activity[$p]['metrics']['ai_cost']['prev'],
                $activity[$p]['metrics']['ai_charged']['now'], $activity[$p]['metrics']['ai_charged']['prev'],
            ];
            $this->assertSame([18, 10, 20, 0], $money('day'));   // 12,4 + 5,3 = 17,7 ⇒ 18đ
            $this->assertSame([48, 0, 42, 0], $money('week'));   // + 20 + 10,2 = 47,9 ⇒ 48đ
            $this->assertTrue($activity['day']['metrics']['ai_cost']['money']);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    #[Test]
    public function counts_cards_and_non_deleted_transactions_per_user(): void
    {
        $ann = User::factory()->create(['name' => 'Ann', 'username' => 'ann']);
        $bob = User::factory()->create(['name' => 'Bob', 'username' => 'bob']);

        $a1 = $this->makeUserCard($ann->id);
        $a2 = $this->makeUserCard($ann->id, ['status' => UserCard::STATUS_INACTIVE]);
        $this->addTransactions($a1, 3, '2026-11-12 08:00:00');
        $this->addTransactions($a2, 2, '2026-11-14 21:30:00');
        Transaction::where('user_card_id', $a1->id)->first()->delete(); // đã xoá: không tính

        $this->makeUserCard($bob->id); // có thẻ, chưa nhập giao dịch

        $response = $this->actingAs($this->admin)->get(route('admin.credit-card.users.index'))->assertOk();
        $rows = collect($response->viewData('rows')->items())->keyBy('user_id');

        $this->assertSame([2, 1, 4], [(int) $rows[$ann->id]->cards, (int) $rows[$ann->id]->active_cards, (int) $rows[$ann->id]->tx_count]);
        $this->assertSame([1, 0], [(int) $rows[$bob->id]->cards, (int) $rows[$bob->id]->tx_count]);
        $this->assertNull($rows[$bob->id]->last_tx_at);
        // active_users = 2: cả hai vừa thêm thẻ (bây giờ) ⇒ có thao tác trong 3 ngày.
        $this->assertSame(['users' => 2, 'cards' => 3, 'transactions' => 4, 'tx_users' => 1, 'ai_users' => 0, 'active_users' => 2, 'active_days' => 3], $response->viewData('summary'));

        $response->assertSee('14/11/2026 21:30')->assertSee('1 đang dùng')->assertSee('Ann');
    }

    #[Test]
    public function sorts_by_transactions_cards_and_last_entry_in_both_directions(): void
    {
        [$u1, $u2, $u3] = User::factory()->count(3)->create()->all();

        $this->addTransactions($this->makeUserCard($u1->id), 5, '2026-11-01 08:00:00');
        $this->makeUserCard($u2->id);
        $this->makeUserCard($u2->id);
        $this->makeUserCard($u2->id); // 3 thẻ, 0 giao dịch
        $c3 = $this->makeUserCard($u3->id);
        $this->makeUserCard($u3->id);
        $this->addTransactions($c3, 2, '2026-11-14 08:00:00');

        $this->assertSame([$u1->id, $u3->id, $u2->id], $this->order());
        $this->assertSame([$u2->id, $u3->id, $u1->id], $this->order(['sort' => 'transactions', 'dir' => 'asc']));
        $this->assertSame([$u2->id, $u3->id, $u1->id], $this->order(['sort' => 'cards']));
        $this->assertSame([$u1->id, $u3->id, $u2->id], $this->order(['sort' => 'cards', 'dir' => 'asc']));
        // Chưa nhập giao dịch nào ⇒ luôn ở cuối, cả hai chiều.
        $this->assertSame([$u3->id, $u1->id, $u2->id], $this->order(['sort' => 'last']));
        $this->assertSame([$u1->id, $u3->id, $u2->id], $this->order(['sort' => 'last', 'dir' => 'asc']));

        $this->actingAs($this->admin)->get(route('admin.credit-card.users.index', ['sort' => 'bogus']))->assertSessionHasErrors('sort');
    }

    #[Test]
    public function card_count_opens_the_users_card_list_without_sensitive_card_data(): void
    {
        $ann = User::factory()->create();
        $visa = $this->makeUserCard($ann->id, ['name' => 'Visa du lịch', 'card_number_last4' => '9876']);
        $old = $this->makeUserCard($ann->id, ['name' => 'Thẻ cũ', 'status' => UserCard::STATUS_INACTIVE]);
        $this->addTransactions($visa, 3, '2026-11-14 10:00:00');
        Transaction::where('user_card_id', $visa->id)->first()->delete();

        $response = $this->actingAs($this->admin)->get(route('admin.credit-card.users.index'))->assertOk();

        $list = $response->viewData('cards')[$ann->id];
        $this->assertSame(['Visa du lịch', 'Thẻ cũ'], $list->pluck('name')->all());
        $this->assertSame([2, 0], $list->pluck('transactions_count')->map(fn ($n) => (int) $n)->all());

        $response->assertSee('data-testid="cc-users-cards-toggle"', false)
            ->assertSee('aria-controls="cc-user-cards-'.$ann->id.'"', false)
            ->assertSee('Visa du lịch')
            ->assertSee('2 giao dịch')
            ->assertSee('nhập 14/11/2026')
            ->assertSee('Ngừng dùng')
            ->assertSee('chưa nhập')
            ->assertDontSee('9876');
        $this->assertNotNull($old->id);
    }

    #[Test]
    public function card_list_shows_the_attached_cashback_policy(): void
    {
        $ann = User::factory()->create();
        $template = $this->makeSystemTemplate(['name' => 'VPBank StepUp 2026']);
        $fromTemplate = $this->makeUserCard($ann->id, ['name' => 'StepUp của Ann']);
        $this->makePolicyForCard($fromTemplate, [], [], ['name' => 'Chính sách StepUp', 'version_no' => 3, 'template_id' => $template->id]);
        $custom = $this->makeUserCard($ann->id, ['name' => 'Thẻ tự cấu hình']);
        $this->makePolicyForCard($custom, [], [], ['name' => 'Tự đặt 1%']);
        $this->makeUserCard($ann->id, ['name' => 'Thẻ trống']);

        $this->actingAs($this->admin)->get(route('admin.credit-card.users.index'))
            ->assertOk()
            ->assertSeeInOrder(['StepUp của Ann', 'Chính sách StepUp', 'bản 3', 'theo mẫu', 'VPBank StepUp 2026'])
            ->assertSee(route('admin.credit-card-policies.show', $template->id), false)
            ->assertSeeInOrder(['Thẻ tự cấu hình', 'Tự đặt 1%', 'tự tạo'])
            ->assertSeeInOrder(['Thẻ trống', 'Chưa gắn chính sách']);
    }

    #[Test]
    public function device_column_shows_mobile_pc_or_both_from_usage_events(): void
    {
        $both = User::factory()->create();
        $phoneOnly = User::factory()->create();
        $noData = User::factory()->create();
        foreach ([$both, $phoneOnly, $noData] as $u) {
            $this->makeUserCard($u->id);
        }

        $event = fn (User $u, ?string $device) => \App\Models\UsageEvent::create([
            'user_id' => $u->id, 'event' => 'visit', 'device' => $device, 'occurred_at' => now(),
        ]);
        $event($both, 'pc');
        $event($both, 'mobile');
        $event($both, 'mobile');
        $event($phoneOnly, 'mobile');
        $event($noData, null); // dòng cũ trước khi có cột thiết bị

        $response = $this->actingAs($this->admin)->get(route('admin.credit-card.users.index'))->assertOk();

        $devices = $response->viewData('devices');
        $this->assertSame(['mobile', 'pc'], $devices[$both->id]);
        $this->assertSame(['mobile'], $devices[$phoneOnly->id]);
        $this->assertArrayNotHasKey($noData->id, $devices->all());

        $response->assertSee('Thiết bị')->assertSee('Điện thoại')->assertSee('Máy tính');
    }

    #[Test]
    public function shows_voice_and_image_entry_counts_for_cards_only(): void
    {
        $ann = User::factory()->create();
        $bob = User::factory()->create();
        $this->makeUserCard($ann->id);
        $this->makeUserCard($bob->id);

        $log = fn (User $u, string $kind, ?string $feature) => \App\Models\GeminiUsageLog::create([
            'user_id' => $u->id, 'kind' => $kind, 'feature' => $feature,
            'cost_usd' => 0, 'usd_vnd' => 25000, 'markup' => 1, 'cost_vnd' => 0, 'charge_vnd' => 0,
        ]);
        $log($ann, 'audio', 'card');
        $log($ann, 'audio', 'card');
        $log($ann, 'image', 'card');
        $log($ann, 'image', 'cash_book'); // Sổ thu chi: không tính
        $log($ann, 'audio', null);        // lượt cũ không rõ tính năng: không tính

        $response = $this->actingAs($this->admin)->get(route('admin.credit-card.users.index'))->assertOk();

        $ai = $response->viewData('aiEntries');
        $this->assertSame([2, 1], [(int) $ai[$ann->id]->voice, (int) $ai[$ann->id]->image]);
        $this->assertArrayNotHasKey($bob->id, $ai->all());
        $response->assertSee('Giọng nói')->assertSee('Hình ảnh')
            ->assertSee('Nhập bằng giọng nói: <b class="text-gray-900">2</b> lần', false);
    }

    #[Test]
    public function money_and_link_columns_are_shown_and_sortable_both_ways(): void
    {
        $ann = User::factory()->create();
        $bob = User::factory()->create();
        $cy = User::factory()->create();
        foreach ([$ann, $bob, $cy] as $u) {
            $this->makeUserCard($u->id);
        }
        $ann->forceFill(['wallet_balance' => 50000])->save();
        $bob->forceFill(['wallet_balance' => 1200])->save();
        $cy->forceFill(['wallet_balance' => 300000])->save();

        $tx = fn (User $u, array $attrs) => \App\Models\WalletTransaction::factory()->create(array_merge([
            'user_id' => $u->id, 'username' => 'u'.$u->id,
        ], $attrs));

        // Chi tiêu AI: chỉ khoản phí AI đã trừ ví (lượt + quyết toán tuần), không tính khoản khác.
        $tx($bob, ['type' => 'adjustment', 'direction' => 'debit', 'amount' => 86, 'reference_type' => 'gemini_usage_log', 'reference_id' => 1]);
        $tx($bob, ['type' => 'adjustment', 'direction' => 'debit', 'amount' => 14, 'reference_type' => 'gemini_settlement', 'reference_id' => 2]);
        $tx($ann, ['type' => 'adjustment', 'direction' => 'debit', 'amount' => 30, 'reference_type' => 'gemini_usage_log', 'reference_id' => 3]);
        $tx($ann, ['type' => 'withdraw', 'direction' => 'debit', 'amount' => 999999]); // rút tiền: không phải AI

        // Tiền chờ về: dòng đơn chưa cộng ví. Tổng tiền hoàn: cashback đã cộng ví.
        $paid = \App\Models\AffiliateOrderItem::factory()->create(['user_id' => $cy->id, 'cashback_amount' => 7000]);
        \App\Models\AffiliateOrderItem::factory()->create(['user_id' => $cy->id, 'cashback_amount' => 5000]);
        \App\Models\AffiliateOrderItem::factory()->create(['user_id' => $ann->id, 'cashback_amount' => 2500]);
        $tx($cy, ['type' => 'cashback', 'direction' => 'credit', 'amount' => 7000, 'reference_type' => 'affiliate_order_item', 'reference_id' => $paid->id]);
        $tx($cy, ['type' => 'cashback', 'direction' => 'credit', 'amount' => 3000, 'status' => 'pending']); // chưa hoàn tất: không tính

        // Link đã tạo.
        $link = fn (User $u) => \App\Models\LinkRequest::create(['user_id' => $u->id, 'original_url' => 'https://shopee.vn/x', 'platform' => 'Shopee', 'status' => 'completed']);
        $link($ann);
        $link($ann);
        $link($ann);
        $link($cy);

        $response = $this->actingAs($this->admin)->get(route('admin.credit-card.users.index'))->assertOk();
        $rows = collect($response->viewData('rows')->items())->keyBy('user_id');

        $this->assertSame(['30.00', '100.00', '0.00'], [$rows[$ann->id]->ai_spend, $rows[$bob->id]->ai_spend, $rows[$cy->id]->ai_spend]);
        $this->assertSame(['50000.00', '1200.00', '300000.00'], [$rows[$ann->id]->wallet, $rows[$bob->id]->wallet, $rows[$cy->id]->wallet]);
        $this->assertSame(['2500.00', '0.00', '5000.00'], [$rows[$ann->id]->pending, $rows[$bob->id]->pending, $rows[$cy->id]->pending]);
        $this->assertSame(['0.00', '0.00', '7000.00'], [$rows[$ann->id]->cashback, $rows[$bob->id]->cashback, $rows[$cy->id]->cashback]);
        $this->assertSame([3, 0, 1], [$rows[$ann->id]->links, $rows[$bob->id]->links, $rows[$cy->id]->links]);

        $response->assertSeeInOrder(['Số thẻ', 'Chi tiêu AI', 'Ví tiền', 'Tiền chờ về', 'Tổng tiền hoàn', 'Link đã tạo', 'Nhập gần nhất'])
            ->assertSee('300.000đ');

        $this->assertSame([$bob->id, $ann->id, $cy->id], $this->order(['sort' => 'ai_spend']));
        $this->assertSame([$cy->id, $ann->id, $bob->id], $this->order(['sort' => 'ai_spend', 'dir' => 'asc']));
        $this->assertSame([$cy->id, $ann->id, $bob->id], $this->order(['sort' => 'wallet']));
        $this->assertSame([$bob->id, $ann->id, $cy->id], $this->order(['sort' => 'wallet', 'dir' => 'asc']));
        $this->assertSame([$cy->id, $ann->id, $bob->id], $this->order(['sort' => 'pending']));
        $this->assertSame([$cy->id, $ann->id, $bob->id], $this->order(['sort' => 'cashback']));
        $this->assertSame([$ann->id, $bob->id, $cy->id], $this->order(['sort' => 'cashback', 'dir' => 'asc']));
        $this->assertSame([$ann->id, $cy->id, $bob->id], $this->order(['sort' => 'links']));
        $this->assertSame([$bob->id, $cy->id, $ann->id], $this->order(['sort' => 'links', 'dir' => 'asc']));
    }

    #[Test]
    public function paginates_25_per_page_after_sorting(): void
    {
        $users = User::factory()->count(27)->create();
        foreach ($users as $i => $u) {
            $this->makeUserCard($u->id);
            $u->forceFill(['wallet_balance' => ($i + 1) * 1000])->save();
        }

        $this->assertCount(25, $this->order(['sort' => 'wallet']));
        $this->assertSame([$users[1]->id, $users[0]->id], $this->order(['sort' => 'wallet', 'page' => 2]));
    }

    #[Test]
    public function search_filters_by_name_username_or_email(): void
    {
        $ann = User::factory()->create(['name' => 'Ann Nguyen', 'username' => 'ann99']);
        $bob = User::factory()->create(['name' => 'Bob', 'username' => 'bob', 'email' => 'bob@example.test']);
        $this->makeUserCard($ann->id);
        $this->makeUserCard($bob->id);

        $this->assertSame([$ann->id], $this->order(['q' => 'nguyen']));
        $this->assertSame([$bob->id], $this->order(['q' => 'bob@example']));
        $this->assertSame([], $this->order(['q' => 'không ai']));
    }
}
