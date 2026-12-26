# PDF export for «ملخص الأصناف المحذوفة حسب المستخدم والصنف»

Branch: `claude/project-thread-dxlxgm` (off `master`). `mpdf/mpdf` ^8.3 and `larament/resources/fonts/Cairo-Bold.ttf` are already committed. No migration.

## What to build

A «تصدير PDF» button next to «تصدير ملخص المحذوفات» in the header of `App\Filament\Widgets\CashierRemovedItemsSummaryTableWidget`. It downloads the PDF directly (no queue): `cashier-removed-items-summary-<Y-m-d-H-i-s>.pdf`. The Excel/CSV export stays as it is.

- Rows = exactly what the table shows with its page filters, sales point tab, user filter, search and sort, but all pages: use Filament's `getTableQueryForExport()`.
- Hide the button when the table is empty.
- Same access as the existing export (no new permission).

## Files

- `App\Services\Reports\RemovedItemsSummaryPdf`: takes the collection of rows, returns the PDF bytes. Owns the mPDF setup.
- `resources/views/pdf/removed-items-summary.blade.php`: the table. Escape every value with `{{ }}`.

## Look (copies the customer's Excel sample)

No title, no date, only this table. A4 portrait, RTL, full width, everything centred and bold, 0.5mm solid black borders, collapsed.

| Part | Text | Background | Size |
|---|---|---|---|
| Header | المستخدم, اسم الصنف, الكمية المحذوفة, قيمة المحذوف (ج.م) | `#F8CBAD` | 13pt |
| Rows | user (or غير محدد), item (or —), quantity, value | white | 11pt |
| Total label | الإجمالي, colspan 3 | `#87CEEB` | 17pt |
| Total value | sum of values | `#B5E6A2` | 15pt |

Column widths from the right: 21%, 26%, 23%, 30%. Cell padding 0.5mm 1mm, 18mm top margin. Header in `<thead>` so it repeats on each page; a row must not split across pages.
Numbers are positive with no trailing zeros: `120`, `12.5`, `1,250`.

## mPDF setup (already proven to render Arabic correctly)

- `fontDir` = `[resource_path('fonts')]`, `fontdata` = `['cairo' => ['R' => 'Cairo-Bold.ttf', 'B' => 'Cairo-Bold.ttf', 'useOTL' => 0xFF, 'useKashida' => 75]]`, `default_font` = `cairo`, `SetDirectionality('rtl')`.
- `tempDir` = `storage_path('app/mpdf')`, created when missing. The default is inside `vendor/`, which is not writable in production.

## Tests (Pest, `tests/Feature/Reports/RemovedItemsSummaryPdfTest.php`)

- The action downloads a file whose content starts with `%PDF`.
- The view shows the rows, the total and escaped HTML in an item name; whole and decimal numbers are formatted as above.
- The user filter narrows the rows and the total.
- The button is hidden when there are no rows.

## Docs

`docs/admin/reports.md` (cashier report row, فصحى) and one line at the top of Unreleased in `CHANGELOG.md`. All UI text is Modern Standard Arabic.
