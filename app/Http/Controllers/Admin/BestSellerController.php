<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AffiliateOrderItem;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Trang "Best Seller" (chỉ Admin): top sản phẩm khách mua nhiều nhất theo từng ngành (category_l1).
 * Nguồn: affiliate_order_items của khách (có user_id), bỏ đơn huỷ/hoàn; ảnh lấy từ link_requests cùng item_id.
 * Chỉ đọc, không đụng tới tiền/ví.
 */
class BestSellerController extends Controller
{
    public const PER_CATEGORY = 10;

    public const RANGES = [
        '7' => '7 ngày',
        '30' => '30 ngày',
        '90' => '90 ngày',
        'all' => 'Tất cả',
    ];

    public const UNCATEGORIZED = 'Chưa phân ngành';

    /** Số sản phẩm ở 2 bảng xếp hạng chung (mọi ngành). */
    public const TOP_ALL = 20;

    /** Cách xem: theo ngành, top lượt mua, top người mua. */
    public const VIEWS = [
        'category' => 'Theo ngành',
        'orders' => 'Top lượt mua',
        'buyers' => 'Top người mua',
    ];

    /** Trạng thái đơn không tính là "đã mua". */
    private const EXCLUDED_STATUSES = [AffiliateOrderItem::STATUS_CANCELLED, 'REFUNDED'];

    public function index(Request $request): View
    {
        $validated = $request->validate([
            'range' => ['nullable', 'in:'.implode(',', array_keys(self::RANGES))],
            'q' => ['nullable', 'string', 'max:100'],
            'view' => ['nullable', 'in:'.implode(',', array_keys(self::VIEWS))],
        ]);
        $range = $validated['range'] ?? '30';
        $mode = $validated['view'] ?? 'category';
        $q = trim((string) ($validated['q'] ?? ''));

        $query = DB::table('affiliate_order_items')
            ->whereNotNull('user_id')
            ->whereNotNull('item_id')
            ->where(fn ($w) => $w->whereNull('order_status')->orWhereNotIn('order_status', self::EXCLUDED_STATUSES));

        if ($range !== 'all') {
            $query->where('ordered_at', '>=', CarbonImmutable::today()->subDays((int) $range - 1));
        }
        if ($q !== '') {
            $like = '%'.addcslashes($q, '%_\\').'%';
            $query->where(fn ($w) => $w->where('item_name', 'like', $like)->orWhere('category_l1', 'like', $like));
        }

        // Một sản phẩm = (sàn, item_id). Lượt mua = số đơn khác nhau; giá TB đơn = tổng tiền hàng / số đơn.
        $products = $query
            ->selectRaw('platform, item_id, MAX(shop_id) as shop_id, MAX(item_name) as item_name, MAX(category_l1) as category,
                COUNT(DISTINCT order_id) as orders, COUNT(DISTINCT user_id) as buyers, SUM(order_amount) as amount')
            ->groupBy('platform', 'item_id')
            ->get();

        // Bảng xếp hạng chung: top lượt mua (hoà thì xét người mua) hoặc top người mua (hoà thì xét lượt mua).
        if ($mode !== 'category') {
            $order = $mode === 'orders'
                ? [['orders', 'desc'], ['buyers', 'desc'], ['amount', 'desc']]
                : [['buyers', 'desc'], ['orders', 'desc'], ['amount', 'desc']];
            $top = $products->sortBy($order)->take(self::TOP_ALL)->values();
            $this->attachImages($top);

            return view('admin.best-sellers.index', [
                'categories' => collect(),
                'top' => $top,
                'mode' => $mode,
                'views' => self::VIEWS,
                'ranges' => self::RANGES,
                'range' => $range,
                'q' => $q,
                'perCategory' => self::PER_CATEGORY,
                'topAll' => self::TOP_ALL,
            ]);
        }

        $categories = $products
            ->groupBy(fn ($p) => trim((string) $p->category) !== '' ? $p->category : self::UNCATEGORIZED)
            ->map(fn (Collection $items, string $name) => [
                'name' => $name,
                'orders' => (int) $items->sum('orders'),
                'products' => $items
                    ->sortBy([['orders', 'desc'], ['buyers', 'desc'], ['amount', 'desc']])
                    ->take(self::PER_CATEGORY)
                    ->values(),
            ])
            ->sortBy([
                fn ($a, $b) => ($a['name'] === self::UNCATEGORIZED) <=> ($b['name'] === self::UNCATEGORIZED),
                fn ($a, $b) => $b['orders'] <=> $a['orders'],
            ])
            ->values();

        $this->attachImages($categories->pluck('products')->flatten(1));

        return view('admin.best-sellers.index', [
            'categories' => $categories,
            'top' => collect(),
            'mode' => $mode,
            'views' => self::VIEWS,
            'ranges' => self::RANGES,
            'range' => $range,
            'q' => $q,
            'perCategory' => self::PER_CATEGORY,
            'topAll' => self::TOP_ALL,
        ]);
    }

    /** Ảnh + link sản phẩm: link_requests mới nhất có cùng item_id (chỉ cho các sản phẩm đang hiện). */
    private function attachImages(Collection $products): void
    {
        $ids = $products->pluck('item_id')->unique()->map(fn ($id) => (string) $id)->values();
        $info = $ids->isEmpty() ? collect() : DB::table('link_requests')
            ->whereIn('item_id', $ids)
            ->whereNotNull('product_image')
            ->orderByDesc('id')
            ->get(['item_id', 'product_image', 'product_link'])
            ->unique('item_id')
            ->keyBy(fn ($r) => (string) $r->item_id);

        foreach ($products as $p) {
            $row = $info[(string) $p->item_id] ?? null;
            $p->image = $row?->product_image;
            $p->url = strcasecmp((string) $p->platform, 'Shopee') === 0 && $p->shop_id
                ? "https://shopee.vn/product/{$p->shop_id}/{$p->item_id}"
                : $row?->product_link;
            $p->avg = (int) $p->orders > 0 ? (float) $p->amount / (int) $p->orders : 0;
        }
    }
}
