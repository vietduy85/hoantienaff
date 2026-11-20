<?php

namespace App\Support\CreditCard;

use App\Models\CreditCard\Bank;

/**
 * Tên THƯƠNG HIỆU / tiếng Anh / tên cũ của ngân hàng — chỉ để TÌM KIẾM và hiển thị.
 *
 * Bảng `credit_card_banks` lưu tên pháp lý tiếng Việt ("Kỹ Thương") + mã ("TCB"), trong khi người
 * dùng hay gõ tên thương hiệu ("Techcombank") hoặc tiếng Anh ("Maritime Bank"). Danh sách này nằm
 * trong code (không ghi DB, không đụng `aliases` — cột đó dành cho MÃ legacy dùng khi import/khớp).
 * Phần tử ĐẦU TIÊN là tên thương hiệu hiển thị.
 */
final class BankSearchTerms
{
    /** @var array<string, list<string>> slug => [tên thương hiệu, tên khác…] */
    private const BY_SLUG = [
        'acb' => ['ACB', 'Asia Commercial Bank', 'A Chau'],
        'abbank' => ['ABBank', 'An Binh Bank'],
        'nasb' => ['Bac A Bank', 'BacABank', 'North Asia Bank'],
        'bvb' => ['BaoViet Bank', 'Bao Viet Bank'],
        'vccb' => ['BVBank', 'Viet Capital Bank', 'Ban Viet', 'Timo'],
        'vietinbank' => ['VietinBank', 'Vietnam Industry and Trade Bank', 'CTG'],
        'gpb' => ['GPBank', 'Global Petro Bank'],
        'pvc' => ['PVcomBank', 'PVBank', 'Vietnam Public Bank'],
        'bidv' => ['BIDV', 'Bank for Investment and Development of Vietnam'],
        'dab' => ['DongA Bank', 'Dong A Bank'],
        'seab' => ['SeABank', 'Southeast Asia Bank'],
        'msb' => ['MSB', 'Maritime Bank', 'Vietnam Maritime Bank'],
        'ivb' => ['Indovina Bank'],
        'klb' => ['KienlongBank', 'Kien Long Bank'],
        'tcb' => ['Techcombank', 'Vietnam Technological and Commercial Bank'],
        'vid' => ['Public Bank Vietnam', 'PBVN'],
        'vrb' => ['VRB', 'Vietnam Russia Bank', 'Viet Nga'],
        'shbvn' => ['Shinhan Bank', 'Shinhan'],
        'namabank' => ['Nam A Bank', 'NamABank'],
        'lpb' => ['LPBank', 'LienVietPostBank', 'Lien Viet Post Bank', 'Loc Phat'],
        'pgb' => ['PGBank', 'Prosperity and Growth Bank'],
        'hsbc' => ['HSBC'],
        'mbv' => ['MBV', 'OceanBank', 'Ocean Bank'],
        'vcb' => ['Vietcombank', 'Bank for Foreign Trade of Vietnam'],
        'vba' => ['Agribank', 'Vietnam Bank for Agriculture and Rural Development'],
        'hdb' => ['HDBank', 'Ho Chi Minh City Development Bank'],
        'ocb' => ['OCB', 'Orient Commercial Bank'],
        'mb' => ['MB Bank', 'MBBank', 'Military Bank'],
        'ncb' => ['NCB', 'National Citizen Bank'],
        'vib' => ['VIB', 'Vietnam International Bank'],
        'stb' => ['Sacombank', 'Saigon Thuong Tin'],
        'sgb' => ['Saigonbank', 'Saigon Bank for Industry and Trade'],
        'shb' => ['SHB', 'Saigon Hanoi Bank'],
        'tpb' => ['TPBank', 'Tien Phong Bank'],
        'hlb' => ['Hong Leong Bank'],
        'uob' => ['UOB', 'United Overseas Bank'],
        'vab' => ['VietABank', 'Viet A Bank'],
        'vpb' => ['VPBank', 'Vietnam Prosperity Bank'],
        'cakevpb' => ['Cake', 'Cake by VPBank', 'VPBank'],
        'ubankvpb' => ['Ubank', 'Ubank by VPBank', 'VPBank'],
        'vietbank' => ['Vietbank', 'Viet Nam Thuong Tin'],
        'woori' => ['Woori Bank'],
        'cbb' => ['CBBank', 'Construction Bank'],
        'eib' => ['Eximbank', 'Vietnam Export Import Bank'],
    ];

    /** Tên thương hiệu hiển thị (vd. "Techcombank"); null nếu chưa có trong danh sách. */
    public static function brand(Bank $bank): ?string
    {
        return self::BY_SLUG[strtolower((string) $bank->slug)][0] ?? null;
    }

    /** @return list<string> mọi tên thay thế (thương hiệu, tiếng Anh, tên cũ). */
    public static function terms(Bank $bank): array
    {
        return self::BY_SLUG[strtolower((string) $bank->slug)] ?? [];
    }
}
