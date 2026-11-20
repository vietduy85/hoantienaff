<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\PolicyTemplate;
use Database\Seeders\CreditCardSeeder;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * `credit-card:seed-templates`: tạo mẫu thẻ mới theo slug trên DB đang chạy, không đụng mẫu cũ.
 */
class CreditCardSeedTemplatesCommandTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        // Ngân hàng + danh mục + combo + mẫu cũ, nhưng KHÔNG tạo mẫu nghiên cứu nào.
        $seeder = app(CreditCardSeeder::class);
        $seeder->onlySlugs = ['__none__'];
        $seeder->run();
    }

    #[Test]
    public function it_creates_only_the_requested_templates_and_skips_existing_ones(): void
    {
        $this->artisan('credit-card:seed-templates', ['slugs' => ['msb-visa-travel']])->assertSuccessful();

        $template = PolicyTemplate::query()->system()->where('slug', 'msb-visa-travel')->sole();
        $this->assertSame(1, $template->blueprints()->count());
        $this->assertFalse(PolicyTemplate::query()->system()->where('slug', 'eximbank-visa-platinum-cashback')->exists());

        $template->forceFill(['name' => 'Tên admin đã sửa'])->save();
        $this->artisan('credit-card:seed-templates', ['slugs' => ['msb-visa-travel']])
            ->expectsOutputToContain('Bỏ qua msb-visa-travel')
            ->assertSuccessful();

        $this->assertSame('Tên admin đã sửa', $template->refresh()->name, 'Không ghi đè mẫu đã có.');
        $this->assertSame(1, $template->blueprints()->count());
    }

    #[Test]
    public function dry_run_rolls_back_and_unknown_slugs_are_reported(): void
    {
        $this->artisan('credit-card:seed-templates', ['slugs' => ['eximbank-visa-platinum-cashback', 'khong-co'], '--dry-run' => true])
            ->expectsOutputToContain('Không có plan nào có slug khong-co')
            ->assertSuccessful();

        $this->assertFalse(PolicyTemplate::query()->system()->where('slug', 'eximbank-visa-platinum-cashback')->exists());
    }
}
