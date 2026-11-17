<?php

namespace App\Support\CreditCard;

use App\Models\CreditCard\Bank;
use Illuminate\Support\Str;

/**
 * Tên ngân hàng IN HOA kiểu tiếng Anh/thương hiệu (VIETCOMBANK, TECHCOMBANK…) để in trên
 * hình thẻ minh họa. Cột `banks.name` là tên tiếng Việt rút gọn ("Ngoại thương Việt Nam")
 * nên không dùng trực tiếp; ngân hàng chưa có trong bảng thì dùng mã `short_name` (ASCII, in hoa).
 */
final class BankDisplayName
{
    /** @var array<string, string> slug => tên hiển thị */
    private const BY_SLUG = [
        'vba' => 'AGRIBANK',
        'vcb' => 'VIETCOMBANK',
        'bidv' => 'BIDV',
        'vietinbank' => 'VIETINBANK',
        'vpb' => 'VPBANK',
        'vib' => 'VIB',
        'eib' => 'EXIMBANK',
        'shb' => 'SHB',
        'tpb' => 'TPBANK',
        'tcb' => 'TECHCOMBANK',
        'msb' => 'MSB',
        'lpb' => 'LPBANK',
        'dab' => 'DONGA BANK',
        'nasb' => 'BAC A BANK',
        'sgb' => 'SAIGONBANK',
        'vietbank' => 'VIETBANK',
        'vccb' => 'BVBANK',
        'klb' => 'KIENLONGBANK',
        'pgb' => 'PGBANK',
        'pvc' => 'PVCOMBANK',
        'acb' => 'ACB',
        'namabank' => 'NAM A BANK',
        'seab' => 'SEABANK',
        'ocb' => 'OCB',
        'vab' => 'VIETABANK',
        'ncb' => 'NCB',
        'vid' => 'VID PUBLIC BANK',
        'bvb' => 'BAOVIET BANK',
        'mbv' => 'MBV',
        'hdb' => 'HDBANK',
        'gpb' => 'GPBANK',
        'stb' => 'SACOMBANK',
        'abbank' => 'ABBANK',
        'hlb' => 'HONG LEONG BANK',
        'shbvn' => 'SHINHAN BANK',
        'vrb' => 'VRB',
        'cbb' => 'CBBANK',
        'uob' => 'UOB',
        'woori' => 'WOORI BANK',
        'ivb' => 'INDOVINA BANK',
        'cakevpb' => 'CAKE BY VPBANK',
        'ubankvpb' => 'UBANK BY VPBANK',
        'mb' => 'MB BANK',
        'hsbc' => 'HSBC',
    ];

    public static function for(?Bank $bank): string
    {
        if ($bank === null) {
            return 'CREDIT CARD';
        }

        return self::BY_SLUG[$bank->slug] ?? Str::upper(Str::ascii((string) ($bank->short_name ?: $bank->name)));
    }
}
