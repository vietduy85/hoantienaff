<?php

namespace App\Support\CreditCard;

use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * Ghi MỘT bảng ra file `.xlsx` tạm cho các nút "Xuất Excel" của module thẻ.
 *
 * Cùng quy ước với `CreditCardReportExporter`: tiền ghi là SỐ (định dạng `#,##0`,
 * đơn vị VND) để Excel cộng/lọc được, chữ ghi kiểu chuỗi tường minh để mã như
 * `0123` không bị Excel đổi thành số. Gọi xong phải xoá file — controller dùng
 * `response()->download(...)->deleteFileAfterSend(true)`.
 *
 * Mỗi cột khai báo `['label' => ..., 'type' => 'text'|'money'|'percent', 'width' => ?int]`.
 * Giá trị `null` ghi ô trống. Phần trăm truyền dạng số phần trăm (12.5 = 12,5%).
 */
final class XlsxTable
{
    private const MONEY_FORMAT = '#,##0';

    private const PERCENT_FORMAT = '0.0%';

    /**
     * @param  array<int, array{label: string, type?: string, width?: int}>  $columns
     * @param  array<int, array<int, mixed>>  $rows
     * @param  array<int, mixed>|null  $totals  dòng tổng (in đậm), cùng thứ tự cột
     */
    public static function write(
        string $sheetTitle,
        string $title,
        ?string $subtitle,
        array $columns,
        array $rows,
        ?array $totals = null,
    ): string {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        // Tên sheet: tối đa 31 ký tự, không dấu để Excel cũ không lỗi.
        $sheet->setTitle(mb_substr(Str::ascii($sheetTitle), 0, 31));

        $sheet->setCellValueExplicit('A1', $title, DataType::TYPE_STRING);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $row = 2;

        if ($subtitle !== null && $subtitle !== '') {
            $sheet->setCellValueExplicit('A2', $subtitle, DataType::TYPE_STRING);
            $row = 3;
        }

        $row++;
        $headerRow = $row;
        $last = Coordinate::stringFromColumnIndex(count($columns));

        foreach ($columns as $i => $column) {
            $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1).$row, $column['label'], DataType::TYPE_STRING);
        }

        $sheet->getStyle('A'.$row.':'.$last.$row)->getFont()->setBold(true);
        $sheet->getStyle('A'.$row.':'.$last.$row)->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2E8F0');

        foreach ($rows as $values) {
            $row++;
            self::writeRow($sheet, $row, $columns, $values);
        }

        if ($totals !== null) {
            $row++;
            self::writeRow($sheet, $row, $columns, $totals);
            $sheet->getStyle('A'.$row.':'.$last.$row)->getFont()->setBold(true);
            $sheet->getStyle('A'.$row.':'.$last.$row)->getFill()
                ->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFF1F5F9');
        }

        foreach ($columns as $i => $column) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))
                ->setWidth($column['width'] ?? (($column['type'] ?? 'text') === 'text' ? 24 : 16));
        }

        $sheet->freezePane('A'.($headerRow + 1));

        $dir = storage_path('app/temp');

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = $dir.DIRECTORY_SEPARATOR.'the-tin-dung-'.now()->format('Ymd_His').'-'.Str::random(6).'.xlsx';

        (new XlsxWriter($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    /**
     * @param  array<int, array{label: string, type?: string, width?: int}>  $columns
     * @param  array<int, mixed>  $values
     */
    private static function writeRow($sheet, int $row, array $columns, array $values): void
    {
        foreach ($columns as $i => $column) {
            $cell = Coordinate::stringFromColumnIndex($i + 1).$row;
            $value = $values[$i] ?? null;

            if ($value === null || $value === '') {
                $sheet->setCellValueExplicit($cell, '', DataType::TYPE_STRING);

                continue;
            }

            switch ($column['type'] ?? 'text') {
                case 'money':
                    $sheet->setCellValue($cell, (float) $value);
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(self::MONEY_FORMAT);
                    break;
                case 'percent':
                    $sheet->setCellValue($cell, ((float) $value) / 100);
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode(self::PERCENT_FORMAT);
                    break;
                default:
                    $sheet->setCellValueExplicit($cell, (string) $value, DataType::TYPE_STRING);
            }
        }
    }
}
