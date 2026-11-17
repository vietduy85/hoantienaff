<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class GuideController extends Controller
{
    /**
     * Nhóm nội dung của Trung tâm hướng dẫn. `hero` = có khối lớn ở đầu trang.
     * Thêm module mới chỉ cần thêm một dòng ở đây rồi gắn `module` cho bài viết.
     */
    protected array $modules = [
        'aff' => ['label' => 'Hoàn Tiền AFF', 'hero' => true],
        'card' => ['label' => 'Thẻ tín dụng', 'hero' => true],
        'tips' => ['label' => 'Mẹo & Kiến thức', 'hero' => false],
    ];

    /**
     * `module`: nhóm của bài; `featured`: hiện ở "Hướng dẫn nổi bật".
     * `view`: bài dựng bằng Blade (có ảnh minh họa); không có thì đọc resources/content/guides/{slug}.md.
     */
    protected array $guides = [
        'cam-nang-san-sale' => [
            'module' => 'aff',
            'featured' => true,
            'title' => 'Cẩm nang săn SALE',
            'icon' => '🎉',
            'badge' => 'Khuyên đọc',
            'badge_color' => 'emerald',
            'read_time' => 5,
            'description' => 'Tổng hợp các kinh nghiệm săn SALE dành cho người mới.',
        ],
        'cach-tao-link-hoan-tien' => [
            'module' => 'aff',
            'featured' => true,
            'title' => 'Cách tạo Link Hoàn Tiền',
            'icon' => '🔗',
            'badge' => 'Quan trọng',
            'badge_color' => 'blue',
            'read_time' => 3,
            'description' => 'Hướng dẫn chi tiết cách tạo link hoàn tiền cho các sàn thương mại điện tử.',
        ],
        'truong-hop-khong-hoan-tien' => [
            'module' => 'tips',
            'featured' => true,
            'title' => 'Những trường hợp KHÔNG được hoàn tiền',
            'icon' => '⚠',
            'badge' => 'Quan trọng',
            'badge_color' => 'red',
            'read_time' => 4,
            'description' => 'Các trường hợp không đủ điều kiện hoàn tiền bạn cần biết.',
        ],
        'tra-cuu-don-hang' => [
            'module' => 'aff',
            'featured' => true,
            'title' => 'Tra cứu đơn hàng',
            'icon' => '📦',
            'badge' => null,
            'badge_color' => null,
            'read_time' => 2,
            'description' => 'Hướng dẫn cách tra cứu trạng thái đơn hàng và tiền hoàn.',
        ],
        'huong-dan-rut-tien' => [
            'module' => 'aff',
            'featured' => false,
            'title' => 'Hướng dẫn rút tiền',
            'icon' => '💰',
            'badge' => null,
            'badge_color' => null,
            'read_time' => 3,
            'description' => 'Các phương thức rút tiền hoàn về tài khoản của bạn.',
        ],
        'cau-hoi-thuong-gap' => [
            'module' => 'tips',
            'featured' => true,
            'title' => 'Câu hỏi thường gặp',
            'icon' => '❓',
            'badge' => 'FAQ',
            'badge_color' => 'purple',
            'read_time' => null,
            'description' => 'Giải đáp các thắc mắc phổ biến về dịch vụ hoàn tiền.',
        ],
        'thuat-ngu-affiliate' => [
            'module' => 'tips',
            'featured' => false,
            'title' => 'Thuật ngữ Affiliate',
            'icon' => '📚',
            'badge' => null,
            'badge_color' => null,
            'read_time' => 4,
            'description' => 'Giải thích các thuật ngữ Affiliate Marketing thông dụng.',
        ],
        'meo-san-flash-sale' => [
            'module' => 'tips',
            'featured' => false,
            'title' => 'Mẹo săn Flash Sale nâng cao',
            'icon' => '🔥',
            'badge' => 'Nâng cao',
            'badge_color' => 'orange',
            'read_time' => 6,
            'description' => 'Kỹ thuật và mẹo săn flash sale hiệu quả từ chuyên gia.',
        ],

        // === Module Thẻ tín dụng: bài dựng bằng Blade, ảnh minh họa có khoanh đỏ chỗ cần bấm ===
        'quan-ly-the' => [
            'module' => 'card',
            'featured' => true,
            'view' => 'guide.card.quan-ly-the',
            'title' => 'Thêm và quản lý thẻ',
            'icon' => '💳',
            'badge' => 'Bắt đầu',
            'badge_color' => 'blue',
            'read_time' => 3,
            'description' => 'Thêm thẻ tín dụng, chọn chính sách hoàn tiền, khai ngày sao kê và hạn thanh toán.',
        ],
        'nhap-giao-dich' => [
            'module' => 'card',
            'featured' => false,
            'view' => 'guide.card.nhap-giao-dich',
            'title' => 'Nhập giao dịch chi tiêu',
            'icon' => '🧾',
            'badge' => null,
            'badge_color' => null,
            'read_time' => 4,
            'description' => 'Nhập tay hoặc nhập nhanh bằng AI (ảnh, giọng nói) để hệ thống tính hoàn tiền cho từng thẻ.',
        ],
        'sao-ke-the' => [
            'module' => 'card',
            'featured' => false,
            'view' => 'guide.card.sao-ke-the',
            'title' => 'Sao kê và nhắc thanh toán',
            'icon' => '📄',
            'badge' => null,
            'badge_color' => null,
            'read_time' => 3,
            'description' => 'Nhập dư nợ theo bảng kê của ngân hàng, theo dõi hạn thanh toán và phí thường niên.',
        ],
        'bao-cao-chi-tieu' => [
            'module' => 'card',
            'featured' => false,
            'view' => 'guide.card.bao-cao-chi-tieu',
            'title' => 'Báo cáo chi tiêu',
            'icon' => '📊',
            'badge' => null,
            'badge_color' => null,
            'read_time' => 4,
            'description' => 'Tạo báo cáo theo thẻ hoặc danh mục, xem nhiều kỳ và xuất Excel.',
        ],
        'so-thu-chi' => [
            'module' => 'card',
            'featured' => false,
            'view' => 'guide.card.so-thu-chi',
            'title' => 'Sổ thu chi',
            'icon' => '📒',
            'badge' => null,
            'badge_color' => null,
            'read_time' => 3,
            'description' => 'Bật Sổ thu chi để ghi các khoản thu và chi ngoài thẻ tín dụng.',
        ],
        'lua-chon-the' => [
            'module' => 'card',
            'featured' => true,
            'view' => 'guide.card.lua-chon-the',
            'title' => 'Lựa chọn thẻ: gợi ý và tối ưu bộ thẻ',
            'icon' => '⭐',
            'badge' => 'Khuyên đọc',
            'badge_color' => 'emerald',
            'read_time' => 5,
            'description' => 'Biết thẻ nào hoàn tiền nhiều nhất cho một khoản chi, hoặc cho cả tháng chi tiêu.',
        ],
        'tra-cuu-the-mcc' => [
            'module' => 'card',
            'featured' => true,
            'view' => 'guide.card.tra-cuu-the-mcc',
            'title' => 'Tra cứu thẻ, MCC và danh mục',
            'icon' => '🔍',
            'badge' => null,
            'badge_color' => null,
            'read_time' => 4,
            'description' => 'Tra mã MCC, chính sách của từng thẻ hoặc thẻ nào hoàn tiền cao cho một danh mục.',
        ],
        'hoan-kep-the-va-aff' => [
            'module' => 'card',
            'featured' => false,
            'pinned' => true, // hiện thành thẻ lớn giữa hai khối module, không nằm trong danh sách thường
            'view' => 'guide.card.hoan-kep-the-va-aff',
            'title' => 'Hoàn tiền kép: thẻ tín dụng + Hoàn Tiền AFF',
            'icon' => '🛍️',
            'badge' => 'Mới',
            'badge_color' => 'emerald',
            'read_time' => 3,
            'description' => 'Mua online qua link HoanTien.xyz và thanh toán bằng thẻ hoàn cao để nhận cả hai khoản hoàn tiền.',
        ],
        'cai-dat-the' => [
            'module' => 'card',
            'featured' => false,
            'view' => 'guide.card.cai-dat-the',
            'title' => 'Cài đặt module thẻ tín dụng',
            'icon' => '⚙️',
            'badge' => null,
            'badge_color' => null,
            'read_time' => 3,
            'description' => 'Đơn vị tiền, chính sách hoàn tiền, danh mục chi tiêu và bật/tắt Sổ thu chi.',
        ],
    ];

    public function index(Request $request)
    {
        // ?module=card: mở sẵn bộ lọc của module (dùng cho nút quay lại từ bài chi tiết).
        $module = (string) $request->query('module', '');

        return view('guide.index', [
            'guides' => $this->guides,
            'modules' => $this->modules,
            'initialFilter' => isset($this->modules[$module]) ? $module : 'all',
        ]);
    }

    /** Hướng dẫn từng bước mua qua Link Facebook (trang riêng, ảnh minh họa dựng bằng HTML). */
    public function facebookLink()
    {
        return view('guide.facebook-link');
    }

    public function show(string $slug)
    {
        if (!isset($this->guides[$slug])) {
            abort(404);
        }

        $guide = $this->guides[$slug];
        $content = null;

        // Bài dựng bằng Blade (có ảnh minh họa) không cần file markdown.
        if (empty($guide['view'])) {
            $path = resource_path("content/guides/{$slug}.md");

            if (!File::exists($path)) {
                abort(404);
            }

            $content = Str::markdown(File::get($path));
        }

        return view('guide.show', [
            'guide' => $guide,
            'slug' => $slug,
            'content' => $content,
            'modules' => $this->modules,
        ]);
    }
}
