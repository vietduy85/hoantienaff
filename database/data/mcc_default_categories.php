<?php

/**
 * Danh mục MẶC ĐỊNH của từng mã MCC (17/11/2026) — dùng cho "Gợi ý thẻ theo MCC".
 *
 * Chỉ gán khi mã khớp RÕ một danh mục hệ thống. Mã không có danh mục phù hợp (rút
 * tiền mặt, chứng khoán, thuế, sửa xe, nội thất, xây dựng…) KHÔNG có ở đây ⇒ người
 * dùng tự chọn danh mục. Admin sửa tiếp ở "Quản trị → Mã MCC & danh mục"; migration
 * chỉ điền mã đang trống nên không ghi đè chỉnh sửa của admin.
 *
 * mcc ⇒ slug danh mục hệ thống
 */
return [
    // Vé máy bay & Du lịch
    '4411' => 've-may-bay-du-lich',
    '4511' => 've-may-bay-du-lich',
    '4582' => 've-may-bay-du-lich',
    '4722' => 've-may-bay-du-lich',
    '4723' => 've-may-bay-du-lich',
    '5962' => 've-may-bay-du-lich',
    '7991' => 've-may-bay-du-lich',

    // Khách sạn & Lưu trú
    '7011' => 'khach-san-luu-tru',
    '7012' => 'khach-san-luu-tru',
    '7032' => 'khach-san-luu-tru',
    '7033' => 'khach-san-luu-tru',

    // Di chuyển
    '4011' => 'goi-xe-di-chuyen',
    '4111' => 'goi-xe-di-chuyen',
    '4112' => 'goi-xe-di-chuyen',
    '4121' => 'goi-xe-di-chuyen',
    '4131' => 'goi-xe-di-chuyen',
    '4784' => 'goi-xe-di-chuyen',
    '4789' => 'goi-xe-di-chuyen',
    '7512' => 'goi-xe-di-chuyen',
    '7513' => 'goi-xe-di-chuyen',
    '7523' => 'goi-xe-di-chuyen',

    // Xăng dầu
    '5172' => 'xang-dau',
    '5541' => 'xang-dau',
    '5542' => 'xang-dau',
    '5552' => 'xang-dau',
    '5983' => 'xang-dau',

    // Bách hoá tổng hợp (tách khỏi Siêu thị 20/11/2026 — ngân hàng coi siêu thị là 5411)
    '5300' => 'bach-hoa-tong-hop',
    '5309' => 'bach-hoa-tong-hop',
    '5310' => 'bach-hoa-tong-hop',
    '5311' => 'bach-hoa-tong-hop',
    '5331' => 'bach-hoa-tong-hop',

    // Siêu thị
    '5399' => 'sieu-thi-tien-loi',
    '5411' => 'sieu-thi-tien-loi',
    '5422' => 'sieu-thi-tien-loi',
    '5441' => 'sieu-thi-tien-loi',
    '5451' => 'sieu-thi-tien-loi',
    '5921' => 'sieu-thi-tien-loi',

    // Cửa hàng tiện lợi
    '5499' => 'cua-hang-tien-loi',

    // Ẩm thực & Ăn uống
    '5462' => 'am-thuc-an-uong',
    '5811' => 'am-thuc-an-uong',
    '5812' => 'am-thuc-an-uong',
    '5813' => 'am-thuc-an-uong',
    '5814' => 'am-thuc-an-uong',

    // Mua sắm trực tuyến / sàn TMĐT
    '5262' => 'san-thuong-mai-dien-tu',
    '5964' => 'mua-sam-truc-tuyen',
    '5965' => 'mua-sam-truc-tuyen',
    '5968' => 'mua-sam-truc-tuyen',
    '5969' => 'mua-sam-truc-tuyen',

    // Ứng dụng số & Dịch vụ giải trí trực tuyến
    '5815' => 'ung-dung-so-dich-vu-giai-tri',
    '5816' => 'ung-dung-so-dich-vu-giai-tri',
    '5817' => 'ung-dung-so-dich-vu-giai-tri',
    '5818' => 'ung-dung-so-dich-vu-giai-tri',

    // Hóa đơn điện, nước, internet, viễn thông
    '4814' => 'hoa-don-dien-nuoc-internet',
    '4816' => 'hoa-don-dien-nuoc-internet',
    '4899' => 'hoa-don-dien-nuoc-internet',
    '4900' => 'hoa-don-dien-nuoc-internet',

    // Thời trang
    '5131' => 'thoi-trang',
    '5137' => 'thoi-trang',
    '5139' => 'thoi-trang',
    '5611' => 'thoi-trang',
    '5621' => 'thoi-trang',
    '5631' => 'thoi-trang',
    '5641' => 'thoi-trang',
    '5651' => 'thoi-trang',
    '5655' => 'thoi-trang',
    '5661' => 'thoi-trang',
    '5681' => 'thoi-trang',
    '5691' => 'thoi-trang',
    '5697' => 'thoi-trang',
    '5698' => 'thoi-trang',
    '5699' => 'thoi-trang',
    '5948' => 'thoi-trang',
    '5949' => 'thoi-trang',

    // Điện máy
    '4812' => 'dien-may',
    '5045' => 'dien-may',
    '5722' => 'dien-may',
    '5732' => 'dien-may',
    '5734' => 'dien-may',
    '5946' => 'dien-may',
    '5997' => 'dien-may',

    // Nhà sách
    '5111' => 'nha-sach',
    '5192' => 'nha-sach',
    '5942' => 'nha-sach',
    '5943' => 'nha-sach',
    '5994' => 'nha-sach',

    // Nhà thuốc
    '5122' => 'nha-thuoc',
    '5912' => 'nha-thuoc',

    // Y tế & Bệnh viện
    '4119' => 'y-te-benh-vien',
    '5047' => 'y-te-benh-vien',
    '5975' => 'y-te-benh-vien',
    '5976' => 'y-te-benh-vien',
    '8011' => 'y-te-benh-vien',
    '8021' => 'y-te-benh-vien',
    '8031' => 'y-te-benh-vien',
    '8041' => 'y-te-benh-vien',
    '8042' => 'y-te-benh-vien',
    '8043' => 'y-te-benh-vien',
    '8049' => 'y-te-benh-vien',
    '8050' => 'y-te-benh-vien',
    '8062' => 'y-te-benh-vien',
    '8071' => 'y-te-benh-vien',
    '8099' => 'y-te-benh-vien',

    // Chăm sóc sắc đẹp
    '5977' => 'cham-soc-sac-dep',
    '7230' => 'cham-soc-sac-dep',
    '7297' => 'cham-soc-sac-dep',
    '7298' => 'cham-soc-sac-dep',

    // Giáo dục & Học phí
    '8211' => 'giao-duc-hoc-phi',
    '8220' => 'giao-duc-hoc-phi',
    '8241' => 'giao-duc-hoc-phi',
    '8244' => 'giao-duc-hoc-phi',
    '8249' => 'giao-duc-hoc-phi',
    '8299' => 'giao-duc-hoc-phi',
    '8351' => 'giao-duc-hoc-phi',

    // Bảo hiểm
    '5960' => 'bao-hiem',
    '6300' => 'bao-hiem',
];
