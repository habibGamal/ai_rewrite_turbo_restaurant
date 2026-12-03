<?php

namespace App\Services\HistoryImport;

final readonly class ValidatedImport
{
    /**
     * @param  list<array{
     *     row: int,
     *     old_number: string,
     *     uuid: string,
     *     date: string,
     *     business_date: string,
     *     type_code: string,
     *     status: string,
     *     payment_status: string,
     *     payment_method: string,
     *     customer_phone: ?string,
     *     sub_total: float,
     *     discount: float,
     *     tax: float,
     *     service: float,
     *     total: float,
     *     profit: float,
     *     notes: string,
     *     already_imported: bool,
     *     items: list<array{
     *         product_id: int,
     *         quantity: float,
     *         price: float,
     *         cost: float,
     *         item_discount: float,
     *         total: float,
     *         notes: ?string,
     *         missing_key?: string,
     *     }>
     * }>  $orders
     * @param  array<string, array{phone: string, name: string, address: ?string, region: ?string, has_whatsapp: bool, first_order_date: string}>  $newCustomers
     * @param  array<string, int>  $existingCustomersByPhone
     * @param  list<ImportError>  $errors
     * @param  list<array{old_name: string, line_count: int, sales_sum: float, suggestions: list<string>}>  $unmatchedProducts
     * @param  list<string>  $liveShiftDates
     * @param  array<string, array{orders: int, sales: float}>  $salesPerMonth
     * @param  list<array{key: string, name: string, price: float, cost: float, barcode: ?string}>  $missingProducts  products to create (inactive, legacy) when $createMissing is on
     */
    public function __construct(
        public array $orders,
        public array $newCustomers,
        public array $existingCustomersByPhone,
        public array $errors,
        public array $unmatchedProducts,
        public array $liveShiftDates,
        public int $totalOrdersInFile,
        public int $skippedOrdersCount,
        public int $totalItemsCount,
        public int $matchedCustomersCount,
        public ?string $dateFrom,
        public ?string $dateTo,
        public array $salesPerMonth,
        public array $missingProducts = [],
        public bool $createMissing = false,
    ) {}

    public function hasBlockingIssues(): bool
    {
        return $this->errors !== [] || (! $this->createMissing && $this->unmatchedProducts !== []);
    }
}
