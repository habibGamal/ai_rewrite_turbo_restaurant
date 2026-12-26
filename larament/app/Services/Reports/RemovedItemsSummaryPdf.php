<?php

namespace App\Services\Reports;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class RemovedItemsSummaryPdf
{
    /**
     * Render the removed items summary PDF bytes from the given table rows.
     *
     * @param  Collection<int, mixed>  $rows
     */
    public function render(Collection $rows): string
    {
        $tempDir = storage_path('app/mpdf');
        File::ensureDirectoryExists($tempDir);

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'orientation' => 'P',
            'margin_top' => 18,
            'tempDir' => $tempDir,
            'fontDir' => [resource_path('fonts')],
            'fontdata' => [
                'cairo' => [
                    'R' => 'Cairo-Bold.ttf',
                    'B' => 'Cairo-Bold.ttf',
                    'useOTL' => 0xFF,
                    'useKashida' => 75,
                ],
            ],
            'default_font' => 'cairo',
        ]);

        $mpdf->SetDirectionality('rtl');
        $mpdf->WriteHTML($this->renderHtml($rows));

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * Render the HTML table passed to mPDF.
     *
     * @param  Collection<int, mixed>  $rows
     */
    public function renderHtml(Collection $rows): string
    {
        return view('pdf.removed-items-summary', $this->prepareData($rows))->render();
    }

    /**
     * Normalize rows, compute the total, and format all numbers.
     *
     * @param  Collection<int, mixed>  $rows
     * @return array{rows: array<int, array{user_name: string, item_name: string, removed_quantity: string, removed_value: string}>, total: string}
     */
    public function prepareData(Collection $rows): array
    {
        $totalValue = 0.0;
        $formattedRows = [];

        foreach ($rows as $row) {
            $userName = (string) (data_get($row, 'user_name') ?? '');
            $itemName = (string) (data_get($row, 'item_name') ?? '');
            $quantity = abs((float) (data_get($row, 'removed_quantity') ?? 0));
            $value = abs((float) (data_get($row, 'removed_value') ?? 0));

            $totalValue += $value;

            $formattedRows[] = [
                'user_name' => $userName !== '' ? $userName : 'غير محدد',
                'item_name' => $itemName !== '' ? $itemName : '—',
                'removed_quantity' => self::formatNumber($quantity, 3),
                'removed_value' => self::formatNumber($value, 2),
            ];
        }

        return [
            'rows' => $formattedRows,
            'total' => self::formatNumber($totalValue, 2),
        ];
    }

    public static function formatNumber(float|int|string|null $value, int $decimals = 2): string
    {
        $formatted = number_format(abs((float) $value), $decimals);

        return str_contains($formatted, '.')
            ? rtrim(rtrim($formatted, '0'), '.')
            : $formatted;
    }
}
