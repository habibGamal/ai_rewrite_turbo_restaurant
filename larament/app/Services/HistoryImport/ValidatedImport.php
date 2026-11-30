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
     *     month: string,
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
     *         row: int,
     *         uuid: string,
     *         product_id: int,
     *         quantity: float,
     *         price: float,
     *         cost: float,
     *         item_discount: float,
     *         item_discount_type: ?string,
     *         total: float,
     *         notes: ?string,
     *     }>
     * }>  $orders
     * @param  array<string, array{phone: string, name: string, address: ?string, region: ?string, has_whatsapp: bool, first_order_date: string}>  $newCustomers
     * @param  array<string, int>  $existingCustomersByPhone
     * @param  list<ImportError>  $errors
     * @param  list<array{old_name: string, line_count: int, sales_sum: float, suggestions: list<string>}>  $unmatchedProducts
     * @param  list<string>  $liveShiftDates
     * @param  array<string, array{orders: int, sales: float}>  $salesPerMonth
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
    ) {}

    public function hasBlockingIssues(): bool
    {
        return $this->errors !== [] || $this->unmatchedProducts !== [];
    }
}
