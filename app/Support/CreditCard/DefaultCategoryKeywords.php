<?php

namespace App\Support\CreditCard;

/**
 * Bộ từ khóa → danh mục MẶC ĐỊNH của hệ thống, khóa theo `slug` danh mục hệ thống.
 *
 * Dùng để gợi ý cho AI khi đọc ảnh/giọng nói. Slug không còn tồn tại (hoặc danh mục
 * bị tắt) thì nhóm đó bị bỏ qua, không lỗi. Người dùng ghi đè riêng qua
 * `CategoryKeywordService`; sửa danh sách này là đổi mặc định cho mọi người chưa tùy chỉnh.
 *
 * Từ khóa càng cụ thể càng tốt (tên thương hiệu); tránh từ quá ngắn/mơ hồ dễ trùng.
 */
class DefaultCategoryKeywords
{
    /** @return array<string, list<string>> slug danh mục => từ khóa */
    public static function all(): array
    {
        return [
            'am-thuc-an-uong' => [
                'highlands', 'phúc long', 'the coffee house', 'starbucks', 'trung nguyên', 'cộng cà phê',
                'gong cha', 'tocotoco', 'kfc', 'lotteria', 'jollibee', 'mcdonald', 'pizza hut', 'domino',
                'grabfood', 'shopeefood', 'baemin', 'nhà hàng', 'quán ăn', 'cà phê', 'cafe', 'trà sữa',
                'phở', 'bún', 'lẩu', 'bánh mì', 'cơm',
            ],
            'sieu-thi-tien-loi' => [
                'winmart', 'co.opmart', 'coopmart', 'big c', 'lotte mart', 'aeon', 'mega market', 'emart',
                'bách hóa xanh', 'siêu thị',
            ],
            'cua-hang-tien-loi' => ['circle k', 'family mart', 'ministop', '7-eleven', 'gs25', 'b\'s mart'],
            'xang-dau' => ['petrolimex', 'pv oil', 'comeco', 'mipec', 'xăng', 'cây xăng'],
            'goi-xe-di-chuyen' => ['grab', 'be group', 'gojek', 'xanh sm', 'vinasun', 'mai linh', 'taxi', 'gửi xe', 'grabcar', 'grabbike'],
            've-may-bay-du-lich' => ['vietnam airlines', 'vietjet', 'bamboo airways', 'vé máy bay', 'traveloka', 'tour du lịch'],
            'khach-san-luu-tru' => ['agoda', 'booking.com', 'khách sạn', 'resort', 'airbnb', 'homestay'],
            'bao-hiem' => ['bảo hiểm', 'prudential', 'manulife', 'bảo việt'],
            'y-te-benh-vien' => ['bệnh viện', 'phòng khám', 'vinmec', 'nha khoa'],
            'giao-duc-hoc-phi' => ['học phí', 'khóa học', 'udemy', 'ielts'],
            'hoa-don-dien-nuoc-internet' => [
                'tiền điện', 'evn', 'tiền nước', 'internet', 'fpt telecom', 'viettel', 'vnpt', 'wifi',
                'cước điện thoại', 'mobifone', 'vinaphone',
            ],
            'chi-tieu-nuoc-ngoai' => ['ngoại tệ', 'nước ngoài'],
            'ung-dung-so-dich-vu-giai-tri' => [
                'netflix', 'spotify', 'youtube premium', 'google play', 'app store', 'icloud', 'steam',
                'fpt play', 'vieon', 'chatgpt', 'canva',
            ],
            'rap-chieu-phim' => ['cgv', 'bhd', 'galaxy cinema', 'lotte cinema', 'beta cinema', 'cinestar', 'rạp phim'],
            'thoi-trang' => ['zara', 'h&m', 'uniqlo', 'canifa', 'ivy moda', 'yame', 'bitis', 'quần áo', 'giày'],
            'shopee' => ['shopee'],
            'tiki' => ['tiki'],
            'lazada' => ['lazada'],
            'tiktok' => ['tiktok'],
            'san-thuong-mai-dien-tu' => ['sendo'],
            'phi' => ['phí thường niên', 'phí chuyển đổi', 'phí giao dịch', 'lãi suất'],
            'cham-soc-sac-dep' => ['spa', 'salon', 'nail', 'mỹ phẩm', 'guardian', 'watsons', 'hasaki', 'cocoon'],
            'nha-thuoc' => ['nhà thuốc', 'long châu', 'pharmacity', 'an khang'],
            'dien-may' => ['thế giới di động', 'điện máy xanh', 'nguyễn kim', 'fpt shop', 'cellphones', 'mediamart'],
            'nha-sach' => ['fahasa', 'nhà sách', 'phương nam'],
        ];
    }
}
