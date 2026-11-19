<?php

namespace Tests\Feature\Admin;

use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\RcgvPage;
use App\Models\User;
use App\Services\CreditCard\Rcgv\RcgvRunControl;
use App\Services\CreditCard\Rcgv\RcgvSyncService;
use App\Services\Push\WebPushSender;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * "Đồng bộ dữ liệu RCGV": quét vào staging, áp MCC chỉ thêm/bổ sung, phân quyền.
 */
class RcgvSyncTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MCC_URL = 'https://rcgv.vn/check-mcc/mcc-5411-sieu-thi/';

    private const CARD_URL = 'https://rcgv.vn/eximbank-visa-platinum-cash-back/';

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::create(['name' => 'credit-cards.view']);
        Permission::create(['name' => 'credit-cards.manage']);

        // Thư mục trạng thái riêng cho test: không đụng lượt quét thật đang chạy.
        $this->stateDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rcgv-test-'.uniqid();
        $this->app->instance(RcgvRunControl::class, new RcgvRunControl($this->stateDir));
    }

    private string $stateDir;

    protected function tearDown(): void
    {
        foreach (glob($this->stateDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->stateDir);
        parent::tearDown();
    }

    private function mccHtml(string $merchants = 'WinMart, Co.opmart, Big C'): string
    {
        return '<html><head><title>MCC 5411 là gì? Mã MCC Siêu thị, cửa hàng thực phẩm | RCGV</title></head><body>'
            .'<p>Trong dữ liệu và quan sát thực tế, các merchant có thể liên quan đến MCC 5411 gồm: '.$merchants.'. Danh sách này không phải cam kết.</p>'
            .'</body></html>';
    }

    private function cardHtml(string $fee = '800.000đ/năm'): string
    {
        return '<html><body><h1>Eximbank Visa Platinum Cash Back</h1>'
            .'<h2>Bảng đánh giá nhanh</h2><table><thead><tr><th>Tiêu chí</th><th>Đánh giá</th></tr></thead><tbody>'
            ."<tr><td>Phí thường niên</td><td>{$fee}</td></tr><tr><td>Mức hoàn tối đa</td><td>1.000.000đ/tháng</td></tr></tbody></table>"
            .'<h2>Khi nào nên dùng Eximbank?</h2><ul><li>Bệnh viện nếu MCC là 8062.</li><li>Giáo dục nếu MCC là 8211, 8220 hoặc 8299.</li><li>Chỉ hoàn 0,3% cho phần còn lại.</li></ul>'
            .'<h2>FAQ</h2><p>MCC 1234 không tính</p></body></html>';
    }

    #[Test]
    public function it_parses_card_facts_and_mcc_codes_only_from_the_usage_section(): void
    {
        $r = RcgvSyncService::parseCard($this->cardHtml());

        $this->assertSame('Eximbank Visa Platinum Cash Back', $r['title']);
        $this->assertSame('800.000đ/năm', $r['data']['facts']['Phí thường niên']);
        $this->assertSame(['8062', '8211', '8220', '8299'], $r['data']['mcc_codes']);
    }

    #[Test]
    public function a_page_without_the_spec_table_is_not_a_card(): void
    {
        $this->assertNull(RcgvSyncService::parseCard('<html><body><h1>Điều khoản</h1></body></html>'));
    }

    #[Test]
    public function it_parses_mcc_name_and_merchants(): void
    {
        $r = RcgvSyncService::parseMcc($this->mccHtml(), self::MCC_URL);

        $this->assertSame('5411', $r['data']['mcc']);
        $this->assertSame('Siêu thị, cửa hàng thực phẩm', $r['data']['name']);
        $this->assertSame(['WinMart', 'Co.opmart', 'Big C'], $r['data']['merchants']);
    }

    #[Test]
    public function discover_classifies_urls_and_scan_tracks_new_changed_unchanged(): void
    {
        $sitemap = fn (array $urls) => '<?xml version="1.0"?><urlset>'.implode('', array_map(fn ($u) => "<url><loc>{$u}</loc></url>", $urls)).'</urlset>';
        $fee = '800.000đ/năm';

        Http::fake(function ($request) use ($sitemap, &$fee) {
            return match ($request->url()) {
                'https://rcgv.vn/post-sitemap.xml' => Http::response($sitemap([self::CARD_URL, 'https://rcgv.vn/chuyen/sau/'])),
                'https://rcgv.vn/page-sitemap.xml' => Http::response($sitemap([self::MCC_URL, 'https://rcgv.vn/lien-he/'])),
                self::MCC_URL => Http::response($this->mccHtml()),
                self::CARD_URL => Http::response($this->cardHtml($fee)),
                default => Http::response('', 404),
            };
        });

        $service = app(RcgvSyncService::class)->withoutDelay();

        $added = $service->discover();
        $this->assertSame(1, $added['card']);
        $this->assertSame(1, $added['mcc']);
        $this->assertSame(2, RcgvPage::count());

        $res = $service->scanBatch(10);
        $this->assertSame(['processed' => 2, 'remaining' => 0, 'errors' => 0], $res);
        $this->assertSame(2, RcgvPage::where('status', 'new')->count());

        // Quét lại, không đổi
        $service->queueRescan();
        $service->scanBatch(10);
        $this->assertSame(2, RcgvPage::where('status', 'unchanged')->count());

        // Trang thẻ đổi phí ⇒ changed
        $fee = '1.000.000đ/năm';
        $service->queueRescan();
        $service->scanBatch(10);
        $this->assertSame('changed', RcgvPage::where('kind', 'card')->first()->status);
        $this->assertSame('unchanged', RcgvPage::where('kind', 'mcc')->first()->status);

        // Không bao giờ gọi /wp-json/
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'wp-json'));
    }

    #[Test]
    public function a_failed_fetch_is_recorded_as_error_and_not_applied(): void
    {
        Http::fake(['*' => Http::response('', 503)]);
        $page = $this->makeMccPage();
        $page->update(['status' => 'pending']);

        $res = app(RcgvSyncService::class)->withoutDelay()->scanBatch(5);

        $this->assertSame(1, $res['errors']);
        $this->assertSame('error', $page->fresh()->status);
    }

    #[Test]
    public function applying_a_new_mcc_creates_it_as_unverified(): void
    {
        $page = $this->makeMccPage();

        $this->assertSame('created', app(RcgvSyncService::class)->applyMcc($page));

        $code = MccCode::where('mcc', '5411')->first();
        $this->assertSame('Siêu thị, cửa hàng thực phẩm', $code->description_vi);
        $this->assertSame('WinMart, Co.opmart', $code->keywords);
        $this->assertSame(MccCode::STATUS_UNVERIFIED, $code->verification_status);
        $this->assertSame('applied', $page->fresh()->status);
    }

    #[Test]
    public function applying_an_existing_mcc_never_overwrites_admin_content(): void
    {
        MccCode::create(['mcc' => '5411', 'description_vi' => 'Mô tả do admin', 'keywords' => 'winmart, Lotte']);
        $page = $this->makeMccPage();

        $this->assertSame('updated', app(RcgvSyncService::class)->applyMcc($page));

        $code = MccCode::where('mcc', '5411')->first();
        $this->assertSame('Mô tả do admin', $code->description_vi);
        $this->assertSame('winmart, Lotte, Co.opmart', $code->keywords); // không trùng winmart, giữ thứ tự
    }

    #[Test]
    public function applying_twice_is_idempotent(): void
    {
        $page = $this->makeMccPage();
        $service = app(RcgvSyncService::class);

        $service->applyMcc($page);
        $this->assertSame('unchanged', $service->applyMcc($page->fresh()));
        $this->assertSame(1, MccCode::where('mcc', '5411')->count());
    }

    #[Test]
    public function only_managers_can_scan_and_apply_but_viewers_can_look(): void
    {
        $viewer = User::factory()->create()->givePermissionTo('credit-cards.view');
        $manager = User::factory()->create()->givePermissionTo(['credit-cards.view', 'credit-cards.manage']);
        $member = User::factory()->create();
        $page = $this->makeMccPage();

        $this->actingAs($member)->get(route('admin.credit-card.rcgv-sync.index'))->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.credit-card.rcgv-sync.index'))->assertOk()->assertSee('5411');
        $this->actingAs($viewer)->post(route('admin.credit-card.rcgv-sync.apply-mcc'), ['ids' => [$page->id]])->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.credit-card.rcgv-sync.start'))->assertForbidden();
        $this->actingAs($viewer)->get(route('admin.credit-card.rcgv-sync.status'))->assertOk()->assertJsonStructure(['status', 'pending_mcc', 'pending_card']);

        $this->actingAs($manager)->post(route('admin.credit-card.rcgv-sync.apply-mcc'), ['ids' => [$page->id]])->assertRedirect();
        $this->assertSame(1, MccCode::where('mcc', '5411')->count());
    }

    #[Test]
    public function it_refuses_hosts_other_than_rcgv(): void
    {
        Http::fake();
        RcgvPage::create([
            'kind' => 'mcc', 'url' => 'https://evil.example/check-mcc/mcc-5411-x/', 'url_hash' => hash('sha256', 'x'),
            'mcc' => '5411', 'status' => 'pending',
        ]);

        $res = app(RcgvSyncService::class)->withoutDelay()->scanBatch(5);

        $this->assertSame(1, $res['errors']);
        Http::assertNothingSent();
    }

    private function fakeSite(?callable $onMcc = null): void
    {
        $sitemap = fn (array $urls) => '<?xml version="1.0"?><urlset>'.implode('', array_map(fn ($u) => "<url><loc>{$u}</loc></url>", $urls)).'</urlset>';

        Http::fake(function ($request) use ($sitemap, $onMcc) {
            if ($request->url() === self::MCC_URL && $onMcc) {
                $onMcc();
            }

            return match ($request->url()) {
                'https://rcgv.vn/post-sitemap.xml' => Http::response($sitemap([self::CARD_URL])),
                'https://rcgv.vn/page-sitemap.xml' => Http::response($sitemap([self::MCC_URL])),
                self::MCC_URL => Http::response($this->mccHtml()),
                self::CARD_URL => Http::response($this->cardHtml()),
                default => Http::response('', 404),
            };
        });
        $this->app->instance(RcgvSyncService::class, app(RcgvSyncService::class)->withoutDelay());
    }

    private function fakePush(): object
    {
        $push = new class extends WebPushSender
        {
            public array $sent = [];

            public function send(Collection $subscriptions, string $title, string $body, string $url): int
            {
                $this->sent[] = compact('title', 'body', 'url');

                return 1;
            }
        };
        $this->app->instance(WebPushSender::class, $push);

        return $push;
    }

    #[Test]
    public function background_scan_does_mcc_before_cards_then_notifies(): void
    {
        $this->fakeSite();
        $push = $this->fakePush();

        $this->assertSame(0, Artisan::call('credit-card:rcgv-scan'));

        $order = collect(Http::recorded())->map(fn ($p) => $p[0]->url())
            ->filter(fn ($u) => in_array($u, [self::MCC_URL, self::CARD_URL]))->values()->all();
        $this->assertSame([self::MCC_URL, self::CARD_URL], $order);

        $control = app(RcgvRunControl::class);
        $this->assertSame('done', $control->state()['status']);
        $this->assertFalse($control->isRunning());
        $this->assertSame(0, RcgvPage::where('status', 'pending')->count());
        $this->assertCount(1, $push->sent);
        $this->assertStringContainsString('xong', $push->sent[0]['title']);
        $this->assertStringContainsString('MCC mới/đổi: 1', $push->sent[0]['body']);
    }

    #[Test]
    public function stop_request_halts_before_cards_and_keeps_them_pending(): void
    {
        $control = app(RcgvRunControl::class);
        $this->fakeSite(fn () => $control->requestStop());
        $push = $this->fakePush();

        Artisan::call('credit-card:rcgv-scan');

        $this->assertSame('stopped', $control->state()['status']);
        $this->assertSame('new', RcgvPage::where('kind', 'mcc')->first()->status);
        $this->assertSame('pending', RcgvPage::where('kind', 'card')->first()->status);
        $this->assertStringContainsString('dừng', $push->sent[0]['title']);
    }

    #[Test]
    public function a_second_run_is_refused_while_one_holds_the_lock(): void
    {
        $this->fakeSite();
        $control = app(RcgvRunControl::class);
        $lock = $control->acquire();

        $this->assertTrue($control->isRunning());
        $this->assertSame(1, Artisan::call('credit-card:rcgv-scan'));
        Http::assertNothingSent();

        $this->expectException(\RuntimeException::class);
        try {
            $control->start();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    #[Test]
    public function start_launches_the_artisan_command_detached_and_marks_running(): void
    {
        $launched = [];
        $control = new class($this->stateDir, $launched) extends RcgvRunControl
        {
            public function __construct(string $dir, public array &$launched)
            {
                parent::__construct($dir);
            }

            protected function launch(string $command): void
            {
                $this->launched[] = $command;
            }
        };

        $control->start();

        $this->assertCount(1, $launched);
        $this->assertStringContainsString('credit-card:rcgv-scan', $launched[0]);
        $this->assertStringContainsString('start /B', $launched[0]);
        $this->assertStringContainsString('php.exe', $launched[0]);
        // Chưa có tiến trình nào giữ khoá ⇒ trạng thái "running" bị coi là bị ngắt.
        $this->assertSame('interrupted', $control->state()['status']);
    }

    private function makeMccPage(): RcgvPage
    {
        $data = ['mcc' => '5411', 'name' => 'Siêu thị, cửa hàng thực phẩm', 'merchants' => ['WinMart', 'Co.opmart']];

        return RcgvPage::create([
            'kind' => 'mcc', 'url' => self::MCC_URL, 'url_hash' => hash('sha256', self::MCC_URL),
            'mcc' => '5411', 'title' => 'MCC 5411', 'parsed' => $data,
            'content_hash' => hash('sha256', json_encode($data)), 'status' => 'new',
        ]);
    }
}
