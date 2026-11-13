{{--
    Ô icon của một danh mục chi tiêu (chỉ để NHÌN cho nhanh, không ảnh hưởng tính tiền).

    Danh mục không lưu icon trong DB nên đoán theo TÊN (bỏ dấu, chữ thường) — áp được
    cả danh mục người dùng tự tạo. Không khớp từ khoá nào ⇒ icon thẻ màu xám.
    Dùng: <x-credit-card.category-icon :name="$row['category_name']" />
--}}
@props(['name' => null])
@php
    $key = ' '.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii((string) $name)).' ';
    $map = [
        [['bao hiem'], 'shield', 'blue'],
        [['shopee', 'lazada', 'tiki', 'tiktok', 'thuong mai', 'truc tuyen', 'thoi trang', 'sac dep'], 'bag', 'orange'],
        [['sieu thi', 'tien loi', 'dien may'], 'cart', 'violet'],
        [['am thuc', 'an uong', 'nha hang', 'cafe', 'ca phe'], 'food', 'amber'],
        [['xang'], 'fuel', 'red'],
        [['di chuyen', 'may bay', 'du lich', 'khach san', 'luu tru', 'nuoc ngoai'], 'plane', 'sky'],
        [['y te', 'benh vien', 'nha thuoc'], 'heart', 'red'],
        [['giao duc', 'hoc phi', 'nha sach'], 'book', 'blue'],
        [['hoa don', 'dien', 'nuoc', 'internet', 'ung dung', 'giai tri'], 'bolt', 'amber'],
        [['hoan tien', 'huy giao dich', ' phi '], 'coins', 'green'],
    ];
    [$icon, $tone] = ['card', 'gray'];
    foreach ($map as [$words, $i, $t]) {
        foreach ($words as $word) {
            if (str_contains($key, $word)) {
                [$icon, $tone] = [$i, $t];
                break 2;
            }
        }
    }
@endphp
<span {{ $attributes->merge(['class' => 'cat-ic tone-'.$tone]) }} aria-hidden="true"><x-credit-card.icon :name="$icon" :size="20" /></span>
