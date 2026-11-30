<?php

namespace App\Services\HistoryImport;

final readonly class WorkbookData
{
    /**
     * @param  list<array{row: int, phone: mixed, name: mixed, address: mixed, region: mixed, has_whatsapp: mixed}>  $customers
     * @param  list<array{row: int, old_number: mixed, date: mixed, type_label: mixed, status_label: mixed, customer_phone: mixed, customer_name: mixed, discount: mixed, tax: mixed, service: mixed, total: mixed, payment_method: mixed, notes: mixed}>  $orders
     * @param  list<array{row: int, old_order_number: mixed, barcode: mixed, product_name: mixed, quantity: mixed, price: mixed, item_discount: mixed, cost: mixed, notes: mixed}>  $items
     * @param  list<array{row: int, old_name: mixed, system_target: mixed}>  $mappings
     * @param  list<ImportError>  $structureErrors
     */
    public function __construct(
        public array $customers,
        public array $orders,
        public array $items,
        public array $mappings,
        public array $structureErrors,
    ) {}
}
