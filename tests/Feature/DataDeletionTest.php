<?php

namespace Tests\Feature;

use App\Mail\DataDeletionCompletedMail;
use App\Mail\DataDeletionVerifyMail;
use App\Models\DataDeletionRequest;
use App\Models\SocialReel;
use App\Models\SocialReelComment;
use App\Models\User;
use App\Services\Social\DataDeletionService;
use App\Services\Social\MetaConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Trang công khai /data-deletion + quy trình xác minh email + Admin xử lý (không xóa tự động). */
class DataDeletionTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'EAAB-SECRET-PAGE-TOKEN-1234567890';

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Role::create(['name' => 'Admin']);
        Role::create(['name' => 'Member']);

        $this->admin = User::factory()->create(['username' => 'dd-admin']);
        $this->admin->assignRole('Admin');
        $this->member = User::factory()->create(['username' => 'dd-member', 'email' => 'Owner@Example.com', 'wallet_balance' => 123456.78]);
        $this->member->assignRole('Member');

        config([
            'services.meta.page_id' => null,
            'services.meta.page_token' => null,
            'services.meta.ig_user_id' => null,
            'services.meta.ig_token' => null,
        ]);

        app(MetaConfig::class)->save([
            'enabled' => true,
            'page_id' => '1122334455',
            'page_token' => self::SECRET,
            'ig_user_id' => '99887766',
            'ig_token' => self::SECRET.'-IG',
        ]);
    }

    private function payload(array $over = []): array
    {
        return array_merge([
            'email' => 'owner@example.com',
            'platform' => 'facebook',
            'account' => 'Trai Cay Gia Si 1122334455',
            'confirm' => '1',
        ], $over);
    }

    private function makeRequest(string $status = DataDeletionRequest::VERIFIED, array $over = []): DataDeletionRequest
    {
        return DataDeletionRequest::create(array_merge([
            'reference' => 'DDR-TEST000001',
            'email' => 'owner@example.com',
            'platform' => 'facebook',
            'account' => 'Trai Cay Gia Si 1122334455',
            'status' => $status,
            'verified_at' => $status === DataDeletionRequest::VERIFIED ? now() : null,
        ], $over));
    }

    private function reel(string $platform = 'facebook'): SocialReel
    {
        return SocialReel::create([
            'platform' => $platform,
            'media_id' => $platform.'-1',
            'permalink' => 'https://www.facebook.com/reel/1',
            'is_active' => true,
            'verified_at' => now(),
        ]);
    }

    private function comment(User $user, SocialReel $reel, string $platform = 'facebook'): SocialReelComment
    {
        return SocialReelComment::create([
            'social_reel_id' => $reel->id,
            'user_id' => $user->id,
            'platform' => $platform,
            'is_test' => true,
            'message' => 'inbox em https://shope.ee/abc',
            'status' => 'published',
            'platform_comment_id' => 'cmt-'.$platform.$user->id,
        ]);
    }

    public function test_public_page_is_accessible_without_login_and_has_required_content(): void
    {
        $html = $this->get('/data-deletion')->assertOk()->getContent();

        foreach (['data-testid="dd-form"', 'name="email"', 'name="platform"', 'name="account"',
            'mailto:tintuctonghop101@gmail.com', 'Quy trình xác minh', 'Facebook', 'Instagram', 'viewport'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        // Không lộ token/secret ra trang công khai.
        $this->assertStringNotContainsString(self::SECRET, $html);
    }

    public function test_submit_creates_pending_request_and_sends_verification_email_only(): void
    {
        Mail::fake();

        $this->post('/data-deletion', $this->payload())->assertRedirect(route('data-deletion.show'))
            ->assertSessionHas('submitted_reference');

        $req = DataDeletionRequest::firstOrFail();
        $this->assertSame(DataDeletionRequest::PENDING_VERIFICATION, $req->status);
        $this->assertSame('owner@example.com', $req->email);
        $this->assertNull($req->verified_at);
        Mail::assertSent(DataDeletionVerifyMail::class, 1);

        // Chưa xác minh: kết nối và comment không bị đụng tới.
        $this->assertSame(self::SECRET, app(MetaConfig::class)->pageToken());
    }

    public function test_verification_token_is_stored_only_as_hash_and_not_in_any_column(): void
    {
        Mail::fake();
        $this->post('/data-deletion', $this->payload());

        $sent = null;
        Mail::assertSent(DataDeletionVerifyMail::class, function ($mail) use (&$sent) {
            $sent = $mail->verifyUrl;

            return true;
        });
        $token = basename(parse_url($sent, PHP_URL_PATH));

        $row = \DB::table('data_deletion_requests')->first();
        $this->assertNotSame($token, $row->verification_token_hash);
        $this->assertSame(hash('sha256', $token), $row->verification_token_hash);
        $this->assertStringNotContainsString($token, json_encode($row));
    }

    public function test_submit_validates_input_and_rejects_honeypot(): void
    {
        Mail::fake();

        $this->post('/data-deletion', $this->payload(['email' => 'khong-hop-le']))->assertSessionHasErrors('email');
        $this->post('/data-deletion', $this->payload(['platform' => 'tiktok']))->assertSessionHasErrors('platform');
        $this->post('/data-deletion', $this->payload(['account' => '']))->assertSessionHasErrors('account');
        $this->post('/data-deletion', $this->payload(['confirm' => null]))->assertSessionHasErrors('confirm');
        $this->post('/data-deletion', $this->payload(['website' => 'http://spam.test']))->assertSessionHasErrors('website');

        $this->assertSame(0, DataDeletionRequest::count());
        Mail::assertNothingSent();
    }

    public function test_per_email_rate_limit_blocks_mail_bombing(): void
    {
        Mail::fake();
        RateLimiter::clear('data-deletion:'.sha1('owner@example.com'));

        foreach (range(1, 3) as $i) {
            $this->post('/data-deletion', $this->payload())->assertSessionDoesntHaveErrors();
        }
        $this->post('/data-deletion', $this->payload())->assertSessionHasErrors('email');

        $this->assertSame(3, DataDeletionRequest::count());
        Mail::assertSent(DataDeletionVerifyMail::class, 3);
    }

    public function test_verify_link_marks_verified_but_wrong_token_does_not(): void
    {
        [$req, $token] = app(DataDeletionService::class)->submit('owner@example.com', 'facebook', 'x page');

        $this->get(route('data-deletion.verify', [$req->reference, 'sai-token']))->assertRedirect(route('data-deletion.show'))
            ->assertSessionHas('verify_result', 'invalid');
        $this->assertSame(DataDeletionRequest::PENDING_VERIFICATION, $req->fresh()->status);

        $this->get(route('data-deletion.verify', [$req->reference, $token]))->assertSessionHas('verify_result', 'verified');
        $fresh = $req->fresh();
        $this->assertSame(DataDeletionRequest::VERIFIED, $fresh->status);
        $this->assertNotNull($fresh->verified_at);
        $this->assertNull($fresh->verification_token_hash);

        // Dùng lại liên kết: không đổi gì.
        $this->get(route('data-deletion.verify', [$req->reference, $token]))->assertSessionHas('verify_result', 'already');
    }

    public function test_expired_verification_link_is_refused(): void
    {
        [$req, $token] = app(DataDeletionService::class)->submit('owner@example.com', 'facebook', 'x page');
        $req->update(['verification_sent_at' => now()->subHours(DataDeletionService::VERIFY_TTL_HOURS + 1)]);

        $this->get(route('data-deletion.verify', [$req->reference, $token]))->assertSessionHas('verify_result', 'expired');
        $this->assertSame(DataDeletionRequest::PENDING_VERIFICATION, $req->fresh()->status);
    }

    public function test_unverified_request_cannot_be_processed_and_nothing_is_deleted(): void
    {
        $req = $this->makeRequest(DataDeletionRequest::PENDING_VERIFICATION);
        $this->comment($this->member, $this->reel());

        $this->actingAs($this->admin)->post(route('admin.data-deletion.process', $req), ['disconnect' => '1'])
            ->assertSessionHas('error');

        $this->assertSame(DataDeletionRequest::PENDING_VERIFICATION, $req->fresh()->status);
        $this->assertSame(self::SECRET, app(MetaConfig::class)->pageToken());
        $this->assertSame('inbox em https://shope.ee/abc', SocialReelComment::firstOrFail()->message);
    }

    public function test_admin_process_scrubs_only_matching_user_comments_and_keeps_wallet(): void
    {
        Mail::fake();
        $reel = $this->reel();
        $mine = $this->comment($this->member, $reel);
        $other = $this->comment($this->admin, $reel);
        $igOnly = $this->comment($this->member, $this->reel('instagram'), 'instagram');
        $req = $this->makeRequest();

        $this->actingAs($this->admin)->post(route('admin.data-deletion.process', $req))
            ->assertRedirect(route('admin.data-deletion.show', $req));

        $this->assertSame(DataDeletionService::SCRUBBED_MESSAGE, $mine->fresh()->message);
        $this->assertNull($mine->fresh()->platform_comment_id);
        // Người khác và nền tảng khác không bị đụng tới.
        $this->assertSame('inbox em https://shope.ee/abc', $other->fresh()->message);
        $this->assertSame('inbox em https://shope.ee/abc', $igOnly->fresh()->message);
        // Không tích "ngắt kết nối" nên token còn nguyên.
        $this->assertSame(self::SECRET, app(MetaConfig::class)->pageToken());
        // Tiền không đụng tới.
        $this->assertSame('123456.78', (string) $this->member->fresh()->wallet_balance);

        $done = $req->fresh();
        $this->assertSame(DataDeletionRequest::COMPLETED, $done->status);
        $this->assertSame($this->admin->id, $done->processed_by);
        $this->assertSame(1, $done->result['comments_scrubbed']);
        Mail::assertSent(DataDeletionCompletedMail::class, 1);
    }

    public function test_disconnect_clears_facebook_tokens_ids_and_deactivates_reels(): void
    {
        Mail::fake();
        $reel = $this->reel();
        $igReel = $this->reel('instagram');
        $req = $this->makeRequest();

        $this->actingAs($this->admin)->post(route('admin.data-deletion.process', $req), ['disconnect' => '1']);

        $meta = app(MetaConfig::class);
        $this->assertSame('', $meta->pageToken());
        $this->assertSame('', $meta->pageId());
        $this->assertFalse($meta->enabled());
        $this->assertNull($meta->tokenInfo());
        $this->assertFalse($reel->fresh()->is_active);
        $this->assertNull($reel->fresh()->verified_at);
        // Instagram không nằm trong yêu cầu "facebook".
        $this->assertTrue($igReel->fresh()->is_active);
        $this->assertSame('99887766', $meta->igUserId());
        $this->assertSame(['facebook'], $req->fresh()->result['disconnected']);
        // Hồ sơ yêu cầu không chứa token.
        $this->assertStringNotContainsString(self::SECRET, json_encode(\DB::table('data_deletion_requests')->get()));
    }

    public function test_disconnect_both_clears_instagram_too(): void
    {
        Mail::fake();
        $req = $this->makeRequest(DataDeletionRequest::VERIFIED, ['platform' => 'both']);

        $this->actingAs($this->admin)->post(route('admin.data-deletion.process', $req), ['disconnect' => '1']);

        $meta = app(MetaConfig::class);
        $this->assertSame('', $meta->igToken());
        $this->assertSame('', $meta->igUserId());
        $this->assertSame('', $meta->pageToken());
    }

    public function test_env_token_fallback_is_reported_not_silently_ignored(): void
    {
        Mail::fake();
        config(['services.meta.page_token' => 'ENV-TOKEN']);
        $req = $this->makeRequest();

        $this->actingAs($this->admin)->post(route('admin.data-deletion.process', $req), ['disconnect' => '1'])
            ->assertSessionHas('success', fn ($m) => str_contains($m, '.env'));

        $this->assertSame(['facebook'], $req->fresh()->result['env_fallback']);
    }

    public function test_processing_twice_is_idempotent_and_refused(): void
    {
        Mail::fake();
        $req = $this->makeRequest();

        $this->actingAs($this->admin)->post(route('admin.data-deletion.process', $req));
        $this->actingAs($this->admin)->post(route('admin.data-deletion.process', $req), ['disconnect' => '1'])
            ->assertSessionHas('error');

        $this->assertSame(DataDeletionRequest::COMPLETED, $req->fresh()->status);
        // Lần 2 bị từ chối nên token chưa bị ngắt.
        $this->assertSame(self::SECRET, app(MetaConfig::class)->pageToken());
    }

    public function test_no_access_token_is_written_to_logs(): void
    {
        Mail::fake();
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$lines) {
            $lines[] = $e->message.' '.json_encode($e->context);
        });

        $this->reel();
        $req = $this->makeRequest();
        $this->actingAs($this->admin)->post(route('admin.data-deletion.process', $req), ['disconnect' => '1']);

        $this->assertNotEmpty($lines);
        foreach ($lines as $line) {
            $this->assertStringNotContainsString(self::SECRET, $line);
        }
    }

    public function test_reject_marks_request_and_notifies_without_deleting(): void
    {
        Mail::fake();
        $req = $this->makeRequest();

        $this->actingAs($this->admin)->post(route('admin.data-deletion.reject', $req), ['admin_note' => 'Không chứng minh được chủ sở hữu'])
            ->assertRedirect();

        $this->assertSame(DataDeletionRequest::REJECTED, $req->fresh()->status);
        $this->assertSame(self::SECRET, app(MetaConfig::class)->pageToken());
        Mail::assertSent(DataDeletionCompletedMail::class, 1);
    }

    public function test_admin_pages_are_admin_only(): void
    {
        $req = $this->makeRequest();

        $this->get(route('admin.data-deletion.index'))->assertRedirect(route('login'));
        $this->actingAs($this->member)->get(route('admin.data-deletion.index'))->assertForbidden();
        $this->actingAs($this->member)->post(route('admin.data-deletion.process', $req), ['disconnect' => '1'])->assertForbidden();
        $this->assertSame(DataDeletionRequest::VERIFIED, $req->fresh()->status);

        $this->actingAs($this->admin)->get(route('admin.data-deletion.index'))->assertOk()->assertSee('DDR-TEST000001');
        $this->actingAs($this->admin)->get(route('admin.data-deletion.show', $req))->assertOk()->assertSee('data-testid="dd-process-form"', false);
    }

    public function test_status_lookup_needs_matching_reference_and_email(): void
    {
        $req = $this->makeRequest();

        $this->post(route('data-deletion.status'), ['reference' => $req->reference, 'status_email' => 'OWNER@example.com'])
            ->assertSessionHas('status_result', fn ($r) => $r['found'] === true && $r['label'] === 'Đã xác minh, chờ xử lý');

        $this->post(route('data-deletion.status'), ['reference' => $req->reference, 'status_email' => 'khac@example.com'])
            ->assertSessionHas('status_result', fn ($r) => $r['found'] === false);
    }
}
