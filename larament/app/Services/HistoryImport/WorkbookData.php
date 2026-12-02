<?php

namespace App\Services\HistoryImport;

final readonly class WorkbookData
{
    /**
     * @param  iterable<int, array{row: int, phone: mixed, name: mixed, address: mixed, region: mixed, has_whatsapp: mixed}>  $customers
     * @param  iterable<int, array{row: int, old_number: mixed, date: mixed, type_label: mixed, status_label: mixed, customer_phone: mixed, customer_name: mixed, discount: mixed, tax: mixed, service: mixed, total: mixed, payment_method: mixed, notes: mixed}>  $orders
     * @param  iterable<int, array{row: int, old_order_number: mixed, barcode: mixed, product_name: mixed, quantity: mixed, price: mixed, item_discount: mixed, cost: mixed, notes: mixed}>  $items
     * @param  iterable<int, array{row: int, old_name: mixed, system_target: mixed}>  $mappings
     * @param  list<ImportError>  $structureErrors
     *
     * The four sheets are lazy streams read straight from the file: iterate each
     * one at most a few times and never load them into an array.
     */
    public function __construct(
        public iterable $customers,
        public iterable $orders,
        public iterable $items,
        public iterable $mappings,
        public array $structureErrors,
    ) {}
}
