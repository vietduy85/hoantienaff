<?php

namespace Tests\Feature;

use App\Models\AffiliateOrderItem;
use App\Models\Referral;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\ReferralService;
use App\Services\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Giới thiệu bạn bè — luật hiện hành: 5 đơn hoàn thành đầu tiên của bạn mới
 * ⇒ bạn mới 75% hoa hồng sau thuế, người giới thiệu 25% (xem ReferralService).
 */
class ReferralTest extends TestCase
{
    use RefreshDatabase;

    private ReferralService $service;

    private WalletService $wallet;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://hoantien.xyz']);

        $this->service = app(ReferralService::class);
        $this->wallet = app(WalletService::class);
    }

    #[Test]
    public function referral_link_uses_username_on_canonical_domain(): void
    {
        $referrer = User::factory()->create(['username' => '1005']);

        $this->assertSame('https://hoantien.xyz/?ref=1005', $this->service->referralLink($referrer));
    }

    #[Test]
    public function registration_with_valid_ref_creates_referral(): void
    {
        $referrer = User::factory()->create(['username' => '1005']);

        $this->withSession(['referral_ref' => '1005'])
            ->post('/register', [
                'username' => '1008',
                'name' => 'User B',
                'email' => 'b@example.com',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])->assertRedirect(route('dashboard', absolute: false));

        $referred = User::where('username', '1008')->firstOrFail();

        $this->assertDatabaseHas('referrals', [
            'referrer_id' => $referrer->id,
            'referred_user_id' => $referred->id,
            'completed_orders' => 0,
            'status' => Referral::STATUS_PENDING,
            'reward_amount' => 0,
            'rewarded_at' => null,
        ]);

        $this->assertSame($referrer->id, $referred->refresh()->referred_by);
    }

    #[Test]
    public function middleware_captures_ref_from_query(): void
    {
        $this->get('/?ref=1005')->assertSessionHas('referral_ref', '1005');
    }

    /** Shopee: hoa hồng 20.000 ⇒ sau thuế 18.000; tiền hoàn 50% = 9.000 ⇒ bạn mới +4.500, người giới thiệu +4.500. */
    #[Test]
    public function completed_shopee_order_pays_new_user_up_to_75_and_referrer_25_percent(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();

        $item = $this->shopeeItem($referred, 'O1', 20000, 9000);
        $this->wallet->creditCashback($item);

        $this->assertSame(9000.0 + 4500.0, (float) $referred->fresh()->wallet_balance);
        $this->assertSame(4500.0, (float) $referrer->fresh()->wallet_balance);

        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $referred->id,
            'type' => WalletTransaction::TYPE_REFERRAL,
            'reference_type' => Referral::REF_NEW_USER_BONUS,
            'reference_id' => $item->id,
            'amount' => 4500.0,
            'description' => 'Thưởng bạn mới: tăng lên 75% hoa hồng (đơn 1/5)',
        ]);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $referrer->id,
            'type' => WalletTransaction::TYPE_REFERRAL,
            'reference_type' => Referral::REF_REFERRER_BONUS,
            'reference_id' => $item->id,
            'amount' => 4500.0,
            'description' => 'Thưởng giới thiệu bạn 1008: 25% hoa hồng (đơn 1/5)',
        ]);

        $referral = $this->referralFor($referred);
        $this->assertSame(1, (int) $referral->completed_orders);
        $this->assertSame(Referral::STATUS_PENDING, $referral->status);
        $this->assertSame(4500, (int) $referral->reward_amount);
    }

    /** TikTok: hoa hồng thực nhận 10.000 (không trừ thêm thuế); tiền hoàn 70% = 7.000 ⇒ +500 và +2.500. */
    #[Test]
    public function non_shopee_order_uses_net_commission_as_after_tax_base(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();

        $item = $this->makeItem($referred, 'T1', [
            'platform' => 'TikTok',
            'net_commission' => 10000,
            'total_product_commission' => 99999,
            'cashback_rate' => 0.70,
            'cashback_amount' => 7000,
        ]);
        $this->wallet->creditCashback($item);

        $this->assertSame(7500.0, (float) $referred->fresh()->wallet_balance);
        $this->assertSame(2500.0, (float) $referrer->fresh()->wallet_balance);
    }

    #[Test]
    public function only_first_five_orders_are_rewarded(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();

        foreach (range(1, 6) as $n) {
            $this->wallet->creditCashback($this->shopeeItem($referred, 'O'.$n, 20000, 9000));
        }

        $this->assertSame(5, $this->bonusRows($referrer, Referral::REF_REFERRER_BONUS)->count());
        $this->assertSame(5, $this->bonusRows($referred, Referral::REF_NEW_USER_BONUS)->count());
        $this->assertSame(5 * 4500.0, (float) $referrer->fresh()->wallet_balance);
        $this->assertSame(6 * 9000.0 + 5 * 4500.0, (float) $referred->fresh()->wallet_balance);

        $referral = $this->referralFor($referred);
        $this->assertSame(5, (int) $referral->completed_orders);
        $this->assertSame(Referral::STATUS_COMPLETED, $referral->status);
        $this->assertSame(22500, (int) $referral->reward_amount);
        $this->assertNull($referral->rewarded_at);
    }

    #[Test]
    public function multiple_items_of_one_order_use_one_slot(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();

        $this->wallet->creditCashback($this->shopeeItem($referred, 'O1', 20000, 9000));
        $this->wallet->creditCashback($this->shopeeItem($referred, 'O1', 10000, 4500));

        // 2 sản phẩm của cùng đơn đều được thưởng, nhưng chỉ chiếm 1 suất.
        $this->assertSame(4500.0 + 2250.0, (float) $referrer->fresh()->wallet_balance);
        $this->assertSame(1, (int) $this->referralFor($referred)->completed_orders);
        $this->assertSame(2, $this->bonusRows($referrer, Referral::REF_REFERRER_BONUS)->count());
    }

    #[Test]
    public function awarding_the_same_item_twice_does_not_double_pay(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();

        $item = $this->shopeeItem($referred, 'O1', 20000, 9000);
        $this->wallet->creditCashback($item);
        $this->service->awardOrderBonus($item->fresh());
        $this->service->awardOrderBonus($item->fresh());

        $this->assertSame(1, $this->bonusRows($referrer, Referral::REF_REFERRER_BONUS)->count());
        $this->assertSame(1, $this->bonusRows($referred, Referral::REF_NEW_USER_BONUS)->count());
        $this->assertSame(4500.0, (float) $referrer->fresh()->wallet_balance);
    }

    #[Test]
    public function reversed_order_revokes_both_bonuses_and_frees_its_slot(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();

        $items = [];
        foreach (range(1, 5) as $n) {
            $items[$n] = $this->shopeeItem($referred, 'O'.$n, 20000, 9000);
            $this->wallet->creditCashback($items[$n]);
        }
        $this->assertSame(Referral::STATUS_COMPLETED, $this->referralFor($referred)->status);

        // Đơn O3 bị hoàn sau khi đã thưởng.
        $this->wallet->reverseCashback($items[3]);

        $this->assertSame(4 * 4500.0, (float) $referrer->fresh()->wallet_balance);
        $this->assertSame(4 * 9000.0 + 4 * 4500.0, (float) $referred->fresh()->wallet_balance);
        $this->assertDatabaseHas('wallet_transactions', [
            'user_id' => $referrer->id,
            'type' => WalletTransaction::TYPE_REFUND,
            'direction' => WalletTransaction::DIRECTION_DEBIT,
            'reference_type' => Referral::REF_REFERRER_BONUS,
            'reference_id' => $items[3]->id,
            'amount' => 4500.0,
        ]);
        $referral = $this->referralFor($referred);
        $this->assertSame(4, (int) $referral->completed_orders);
        $this->assertSame(Referral::STATUS_PENDING, $referral->status);

        // Đơn hoàn thành kế tiếp được bù vào suất trống.
        $this->wallet->creditCashback($this->shopeeItem($referred, 'O6', 20000, 9000));
        $this->assertSame(5 * 4500.0, (float) $referrer->fresh()->wallet_balance);
        $this->assertSame(5, (int) $this->referralFor($referred)->completed_orders);

        // Reverse lần 2 không trừ thêm.
        $this->wallet->reverseCashback($items[3], throwOnDuplicate: false);
        $this->assertSame(5 * 4500.0, (float) $referrer->fresh()->wallet_balance);
    }

    #[Test]
    public function referrer_without_enough_balance_does_not_block_cashback_reversal(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();

        $item = $this->shopeeItem($referred, 'O1', 20000, 9000);
        $this->wallet->creditCashback($item);
        User::whereKey($referrer->id)->update(['wallet_balance' => 0]); // đã rút hết

        $this->wallet->reverseCashback($item);

        $this->assertSame(0.0, (float) $referred->fresh()->wallet_balance);
        $this->assertTrue($this->wallet->isCashbackReversed($item));
        $this->assertSame(0, WalletTransaction::where('user_id', $referrer->id)->where('type', WalletTransaction::TYPE_REFUND)->count());
    }

    #[Test]
    public function user_without_referral_gets_no_bonus(): void
    {
        $user = User::factory()->create(['username' => '2000']);

        $this->wallet->creditCashback($this->shopeeItem($user, 'O1', 20000, 9000));

        $this->assertSame(9000.0, (float) $user->fresh()->wallet_balance);
        $this->assertSame(0, WalletTransaction::where('type', WalletTransaction::TYPE_REFERRAL)->count());
    }

    #[Test]
    public function zero_cashback_order_is_not_rewarded_and_uses_no_slot(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();

        $item = $this->shopeeItem($referred, 'O1', 0, 0);
        $this->service->awardOrderBonus($item);

        $this->assertSame(0, WalletTransaction::where('type', WalletTransaction::TYPE_REFERRAL)->count());
        $this->assertSame(0, (int) $this->referralFor($referred)->completed_orders);
    }

    #[Test]
    public function legacy_rewarded_referral_gets_no_order_bonus(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();
        $referral = $this->referralFor($referred);
        $referral->update(['reward_amount' => Referral::REWARD_AMOUNT]);
        $this->wallet->creditReferral($referral); // đã thưởng 20k theo luật cũ

        $this->wallet->creditCashback($this->shopeeItem($referred, 'O1', 20000, 9000));

        $this->assertSame(20000.0, (float) $referrer->fresh()->wallet_balance);
        $this->assertSame(9000.0, (float) $referred->fresh()->wallet_balance);
    }

    #[Test]
    public function self_referral_is_ignored(): void
    {
        $this->withSession(['referral_ref' => '1005'])
            ->post('/register', [
                'username' => '1005',
                'name' => 'User A',
                'email' => 'a@example.com',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticated();
        $this->assertDatabaseCount('referrals', 0);
    }

    #[Test]
    public function referrer_cannot_be_changed(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();
        $other = User::factory()->create(['username' => '1010']);

        $this->assertNull($this->service->attachReferrer($referred, $other->username));

        $this->assertDatabaseHas('referrals', [
            'referred_user_id' => $referred->id,
            'referrer_id' => $referrer->id,
        ]);
        $this->assertSame($referrer->id, $referred->fresh()->referred_by);
    }

    #[Test]
    public function invalid_ref_username_is_ignored(): void
    {
        $this->withSession(['referral_ref' => 'khong-ton-tai']);
        $this->post('/register', [
            'username' => '1008',
            'name' => 'User B',
            'email' => 'b@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticated();
        $this->assertDatabaseCount('referrals', 0);
    }

    /** Luật cũ: hàm ghi 20k vẫn idempotent (dùng để đọc/đối chiếu các lượt đã thưởng). */
    #[Test]
    public function legacy_wallet_referral_credit_is_idempotent_by_reference(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();
        $referral = $this->referralFor($referred);
        $referral->update(['reward_amount' => Referral::REWARD_AMOUNT]);

        $first = $this->wallet->creditReferral($referral);
        $second = $this->wallet->creditReferral($referral);

        $this->assertNotNull($first);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(20000.0, (float) $referrer->fresh()->wallet_balance);

        // Unique index (reference_type, reference_id, type) là backstop chặn trùng.
        $this->expectException(QueryException::class);
        WalletTransaction::create([
            'running_no' => 'DUP0001',
            'user_id' => $first->user_id,
            'username' => $first->username,
            'type' => $first->type,
            'direction' => $first->direction,
            'amount' => $first->amount,
            'balance_before' => $first->balance_before,
            'balance_after' => $first->balance_after,
            'reference_type' => $first->reference_type,
            'reference_id' => $first->reference_id,
            'description' => $first->description,
            'status' => $first->status,
        ]);
    }

    #[Test]
    public function credit_referral_with_zero_reward_returns_null(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();

        $this->assertNull($this->wallet->creditReferral($this->referralFor($referred)));
        $this->assertSame(0.0, (float) $referrer->fresh()->wallet_balance);
    }

    #[Test]
    public function referral_page_renders_link_rules_and_list(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();

        $this->actingAs($referrer)
            ->get(route('referrals.index'))
            ->assertOk()
            ->assertSee('Quản lý giới thiệu')
            ->assertSee('https://hoantien.xyz/?ref=1005')
            ->assertSee('75% hoa hồng')
            ->assertSee('25% hoa hồng')
            ->assertSee($referred->username)
            ->assertSee('0/5 đơn')
            ->assertSee('Chưa có đơn')
            ->assertDontSee('data-testid="referral-own-bonus"', false);
    }

    #[Test]
    public function referred_user_sees_own_bonus_progress_and_wallet_rows(): void
    {
        [$referrer, $referred] = $this->makeReferralPair();
        $this->wallet->creditCashback($this->shopeeItem($referred, 'O1', 20000, 9000));

        $this->actingAs($referred)
            ->get(route('referrals.index'))
            ->assertOk()
            ->assertSee('data-testid="referral-own-bonus"', false)
            ->assertSee('1/5 đơn')
            ->assertSee('4.500đ');

        $this->actingAs($referred)
            ->get(route('wallet.index'))
            ->assertOk()
            ->assertSee('Thưởng bạn mới: tăng lên 75% hoa hồng (đơn 1/5)');

        $this->actingAs($referrer)
            ->get(route('wallet.index'))
            ->assertOk()
            ->assertSee('Thưởng giới thiệu bạn 1008: 25% hoa hồng (đơn 1/5)');
    }

    #[Test]
    public function referral_page_renders_empty_state(): void
    {
        $user = User::factory()->create(['username' => '1005']);

        $this->actingAs($user)
            ->get(route('referrals.index'))
            ->assertOk()
            ->assertSee('Danh sách người được giới thiệu')
            ->assertSee('Bạn chưa mời được ai. Hãy chia sẻ link giới thiệu của bạn để nhận thưởng!');
    }

    private function makeReferralPair(): array
    {
        $referrer = User::factory()->create(['username' => '1005', 'wallet_balance' => 0]);
        $referred = User::factory()->create(['username' => '1008', 'wallet_balance' => 0]);
        $this->service->createReferral($referrer, $referred);

        return [$referrer, $referred];
    }

    private function referralFor(User $user): Referral
    {
        return Referral::where('referred_user_id', $user->id)->firstOrFail();
    }

    private function bonusRows(User $user, string $referenceType)
    {
        return WalletTransaction::where('user_id', $user->id)
            ->where('type', WalletTransaction::TYPE_REFERRAL)
            ->where('reference_type', $referenceType)
            ->get();
    }

    private function shopeeItem(User $user, string $orderId, float $commission, float $cashback): AffiliateOrderItem
    {
        return $this->makeItem($user, $orderId, [
            'platform' => 'Shopee',
            'total_product_commission' => $commission,
            'net_commission' => $commission,
            'cashback_rate' => 50,
            'cashback_amount' => $cashback,
        ]);
    }

    private function makeItem(User $user, string $orderId, array $attrs): AffiliateOrderItem
    {
        return AffiliateOrderItem::factory()->create(array_merge([
            'user_id' => $user->id,
            'username' => $user->username,
            'order_id' => $orderId,
            'order_status' => AffiliateOrderItem::STATUS_COMPLETED,
            'affiliate_status' => AffiliateOrderItem::STATUS_COMPLETED,
            'reversed_at' => null,
        ], $attrs));
    }
}
