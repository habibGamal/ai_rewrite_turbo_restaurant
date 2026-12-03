<?php

namespace App\Exports;

use App\Exports\TaxReport\TaxReportSheet;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * «تقرير الضرائب» as an Excel workbook: one RTL sheet each for rate, rule,
 * category, and order type breakdowns.
 */
class TaxReportExport implements WithMultipleSheets
{
    /**
     * @param  array{
     *     totals: array{taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float},
     *     by_rate: array<string, array{rate: ?float, rate_label: string, is_web_tax: bool, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>,
     *     by_rule: array<string, array{rule_id: ?int, rule_name: string, rate_label: string, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>,
     *     by_category: array<string, array{category_id: ?int, category_name: string, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>,
     *     by_order_type: array<string, array{order_type: string, order_type_label: string, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>
     * }  $report
     */
    public function __construct(private readonly array $report) {}

    public function sheets(): array
    {
        $money = fn (float $value): float => round($value, 2);

        return [
            new TaxReportSheet(
                'حسب النسبة',
                ['نسبة الضريبة', 'صافي المبيعات الخاضع', 'الضريبة المحصلة', 'الضريبة المستردة', 'صافي الضريبة'],
                $this->withTotalsRow(
                    array_map(fn (array $row): array => [
                        $row['rate_label'],
                        $money($row['taxable_net_sales']),
                        $money($row['tax_collected']),
                        $money($row['tax_refunded']),
                        $money($row['net_tax']),
                    ], array_values($this->report['by_rate'])),
                    ['الإجمالي', $money($this->report['totals']['taxable_net_sales']), $money($this->report['totals']['tax_collected']), $money($this->report['totals']['tax_refunded']), $money($this->report['totals']['net_tax'])],
                ),
            ),
            new TaxReportSheet(
                'حسب القاعدة',
                ['القاعدة', 'النسبة', 'صافي المبيعات الخاضع', 'الضريبة المحصلة', 'الضريبة المستردة', 'صافي الضريبة'],
                $this->withTotalsRow(
                    array_map(fn (array $row): array => [
                        $row['rule_name'],
                        $row['rate_label'],
                        $money($row['taxable_net_sales']),
                        $money($row['tax_collected']),
                        $money($row['tax_refunded']),
                        $money($row['net_tax']),
                    ], array_values($this->report['by_rule'])),
                    ['الإجمالي', '', $money($this->report['totals']['taxable_net_sales']), $money($this->report['totals']['tax_collected']), $money($this->report['totals']['tax_refunded']), $money($this->report['totals']['net_tax'])],
                ),
            ),
            new TaxReportSheet(
                'حسب الفئة',
                ['الفئة', 'صافي المبيعات الخاضع', 'الضريبة المحصلة', 'الضريبة المستردة', 'صافي الضريبة'],
                $this->withTotalsRow(
                    array_map(fn (array $row): array => [
                        $row['category_name'],
                        $money($row['taxable_net_sales']),
                        $money($row['tax_collected']),
                        $money($row['tax_refunded']),
                        $money($row['net_tax']),
                    ], array_values($this->report['by_category'])),
                    ['الإجمالي', $money($this->report['totals']['taxable_net_sales']), $money($this->report['totals']['tax_collected']), $money($this->report['totals']['tax_refunded']), $money($this->report['totals']['net_tax'])],
                ),
            ),
            new TaxReportSheet(
                'حسب نوع الطلب',
                ['نوع الطلب', 'صافي المبيعات الخاضع', 'الضريبة المحصلة', 'الضريبة المستردة', 'صافي الضريبة'],
                $this->withTotalsRow(
                    array_map(fn (array $row): array => [
                        $row['order_type_label'],
                        $money($row['taxable_net_sales']),
                        $money($row['tax_collected']),
                        $money($row['tax_refunded']),
                        $money($row['net_tax']),
                    ], array_values($this->report['by_order_type'])),
                    ['الإجمالي', $money($this->report['totals']['taxable_net_sales']), $money($this->report['totals']['tax_collected']), $money($this->report['totals']['tax_refunded']), $money($this->report['totals']['net_tax'])],
                ),
            ),
        ];
    }

    /**
     * @param  list<list<string|float>>  $rows
     * @param  list<string|float>|null  $totalsRow
     * @return list<list<string|float>>
     */
    private function withTotalsRow(array $rows, ?array $totalsRow): array
    {
        if ($rows === [] || $totalsRow === null) {
            return $rows;
        }

        $rows[] = $totalsRow;

        return $rows;
    }
}
