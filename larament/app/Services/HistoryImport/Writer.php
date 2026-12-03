<?php

namespace App\Services\HistoryImport;

use App\Enums\OrderStatus;
use App\Enums\ProductType;
use App\Enums\ReturnStatus;
use App\Models\Category;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductBarcode;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Writer
{
    /**
     * @param  (callable(): void)|null  $onDayProcessed
     * @return array<string, mixed>
     */
    public function write(
        ValidatedImport $validated,
        string $filePath,
        int $userId,
        ?callable $onDayProcessed = null,
    ): array {
        $customerIdsByPhone = $validated->existingCustomersByPhone;
        $pendingNewCustomers = $validated->newCustomers;

        /** @var array<string, list<array<string, mixed>>> $ordersByDay */
        $ordersByDay = [];
        foreach ($validated->orders as $order) {
            $ordersByDay[$order['business_date']][] = $order;
        }
        ksort($ordersByDay);

        // Missing products are created first (through Eloquent so ProductObserver runs).
        $createdProducts = $validated->createMissing && $validated->missingProducts !== []
            ? $this->createMissingProducts($validated->missingProducts)
            : ['product_ids' => [], 'ids_by_key' => [], 'category_id' => null];
        $productIdsByKey = $createdProducts['ids_by_key'];

        $createdShiftIds = [];
        $createdOrderIds = [];
        $reusedShiftOrderIds = [];
        $createdCustomerIds = [];

        $importedOrdersCount = 0;
        $skippedOrdersCount = 0;
        $importedItemsCount = 0;
        $importedPaymentsCount = 0;

        foreach ($ordersByDay as $businessDate => $dayOrders) {
            usort($dayOrders, fn (array $a, array $b): int => [$a['date'], $a['row']] <=> [$b['date'], $b['row']]);

            DB::transaction(function () use (
                $businessDate,
                $dayOrders,
                $userId,
                $productIdsByKey,
                &$customerIdsByPhone,
                &$pendingNewCustomers,
                &$createdShiftIds,
                &$createdOrderIds,
                &$reusedShiftOrderIds,
                &$createdCustomerIds,
                &$importedOrdersCount,
                &$skippedOrdersCount,
                &$importedItemsCount,
                &$importedPaymentsCount,
            ): void {
                $dayUuids = array_column($dayOrders, 'uuid');
                $existingUuids = $this->pluckExistingOrderUuids($dayUuids);

                $newOrders = [];
                foreach ($dayOrders as $order) {
                    if ($order['already_imported'] || isset($existingUuids[$order['uuid']])) {
                        $skippedOrdersCount++;

                        continue;
                    }
                    $newOrders[] = $order;
                }

                if ($newOrders === []) {
                    return;
                }

                // 1. Insert new customers needed for today's orders.
                $dayCustomerRows = [];
                $dayNewPhones = [];
                foreach ($newOrders as $order) {
                    $phone = $order['customer_phone'];
                    if ($phone !== null && isset($pendingNewCustomers[$phone])) {
                        $cust = $pendingNewCustomers[$phone];
                        $custTimestamp = HistoryImportHelper::cairoToAppTimestamp($cust['first_order_date']);
                        $dayCustomerRows[] = [
                            'name' => $cust['name'],
                            'phone' => $cust['phone'],
                            'has_whatsapp' => $cust['has_whatsapp'],
                            'address' => $cust['address'],
                            'region' => $cust['region'],
                            'delivery_cost' => 0,
                            'created_at' => $custTimestamp,
                            'updated_at' => $custTimestamp,
                        ];
                        $dayNewPhones[] = $phone;
                        unset($pendingNewCustomers[$phone]);
                    }
                }

                if ($dayCustomerRows !== []) {
                    $insertedCustIds = $this->insertCustomersAndReturnIds($dayCustomerRows, $dayNewPhones);
                    foreach ($insertedCustIds as $phone => $custId) {
                        $customerIdsByPhone[$phone] = $custId;
                        $createdCustomerIds[] = $custId;
                    }
                }

                // 2. Sum day's cash payments from completed orders.
                $dayCashPayments = 0.0;
                foreach ($newOrders as $order) {
                    if ($order['status'] === OrderStatus::COMPLETED->value && $order['payment_method'] === PaymentMethod::CODE_CASH) {
                        $dayCashPayments = round($dayCashPayments + $order['total'], 2);
                    }
                }

                // 3. Create or reuse the day's closed shift.
                $shiftUuid = HistoryImportHelper::shiftUuid($businessDate);
                $existingShift = DB::table('shifts')->where('uuid', $shiftUuid)->first(['id', 'end_cash', 'real_cash']);
                $isReusedShift = $existingShift !== null;

                if ($isReusedShift) {
                    $shiftId = (int) $existingShift->id;
                    $maxOrderNumber = $this->maxOrderNumberForShift($shiftId);

                    if ($dayCashPayments > 0) {
                        $newCash = round(((float) $existingShift->end_cash) + $dayCashPayments, 2);
                        DB::table('shifts')->where('id', $shiftId)->update([
                            'end_cash' => $newCash,
                            'real_cash' => round(((float) $existingShift->real_cash) + $dayCashPayments, 2),
                        ]);
                    }
                } else {
                    $shiftStartAt = HistoryImportHelper::cairoToAppTimestamp("{$businessDate} 00:00:00");
                    $shiftEndAt = HistoryImportHelper::cairoToAppTimestamp("{$businessDate} 23:59:00");

                    DB::table('shifts')->insert([
                        'uuid' => $shiftUuid,
                        'user_id' => $userId,
                        'start_at' => $shiftStartAt,
                        'end_at' => $shiftEndAt,
                        'business_date' => $businessDate,
                        'start_cash' => 0,
                        'end_cash' => $dayCashPayments,
                        'losses_amount' => 0,
                        'real_cash' => $dayCashPayments,
                        'has_deficit' => false,
                        'closed' => true,
                        'money_edited_at' => null,
                        'money_edited_count' => 0,
                        'created_at' => $shiftStartAt,
                        'updated_at' => $shiftEndAt,
                    ]);
                    $shiftId = (int) DB::table('shifts')->where('uuid', $shiftUuid)->value('id');
                    $createdShiftIds[] = $shiftId;
                    $maxOrderNumber = 0;
                }

                // 4. Insert orders in chunks.
                $orderRows = [];
                $newOrderUuids = [];
                $orderAppTimestamps = [];
                foreach ($newOrders as $order) {
                    $maxOrderNumber++;
                    $phone = $order['customer_phone'];
                    $customerId = $phone !== null ? ($customerIdsByPhone[$phone] ?? null) : null;
                    $newOrderUuids[] = $order['uuid'];
                    $orderTimestamp = HistoryImportHelper::cairoToAppTimestamp($order['date']);
                    $orderAppTimestamps[$order['uuid']] = $orderTimestamp;

                    $orderRows[] = [
                        'uuid' => $order['uuid'],
                        'customer_id' => $customerId,
                        'driver_id' => null,
                        'user_id' => null,
                        'shift_id' => $shiftId,
                        'terminal_id' => null,
                        'status' => $order['status'],
                        'type' => $order['type_code'],
                        'sub_total' => $order['sub_total'],
                        'tax' => $order['tax'],
                        'service' => $order['service'],
                        'discount' => $order['discount'],
                        'temp_discount_percent' => 0,
                        'total' => $order['total'],
                        'profit' => $order['profit'],
                        'payment_status' => $order['payment_status'],
                        'return_status' => ReturnStatus::NONE->value,
                        'dine_table_number' => null,
                        'kitchen_notes' => null,
                        'order_notes' => $order['notes'],
                        'order_number' => (string) $maxOrderNumber,
                        'web_pos_diff' => null,
                        'web_preferences' => null,
                        'client_uuid' => null,
                        'web_order_key' => null,
                        'fees_total' => 0,
                        'equipment_total' => 0,
                        'equipment_cost' => 0,
                        'guests_count' => null,
                        'created_at' => $orderTimestamp,
                        'updated_at' => $orderTimestamp,
                    ];
                }

                $this->insertChunked('orders', $orderRows);
                $importedOrdersCount += count($orderRows);

                $orderIdsByUuid = $this->pluckOrderIdsByUuid($newOrderUuids);
                foreach ($orderIdsByUuid as $orderId) {
                    $createdOrderIds[] = $orderId;
                    if ($isReusedShift) {
                        $reusedShiftOrderIds[] = $orderId;
                    }
                }

                // 5. Insert order_items and payments in chunks.
                $itemRows = [];
                $paymentRows = [];
                foreach ($newOrders as $order) {
                    $orderId = $orderIdsByUuid[$order['uuid']];
                    $orderTimestamp = $orderAppTimestamps[$order['uuid']];

                    foreach ($order['items'] as $idx => $item) {
                        $itemRows[] = [
                            'uuid' => HistoryImportHelper::itemUuid($order['old_number'], $idx + 1),
                            'order_id' => $orderId,
                            'product_id' => $item['product_id'] !== 0
                                ? $item['product_id']
                                : ($productIdsByKey[$item['missing_key'] ?? ''] ?? 0),
                            'quantity' => $item['quantity'],
                            'price' => $item['price'],
                            'cost' => $item['cost'],
                            'total' => $item['total'],
                            'notes' => $item['notes'],
                            'item_discount' => $item['item_discount'],
                            'item_discount_type' => $item['item_discount'] > 0 ? 'value' : null,
                            'item_discount_percent' => null,
                            'created_at' => $orderTimestamp,
                            'updated_at' => $orderTimestamp,
                        ];
                    }

                    if ($order['status'] === OrderStatus::COMPLETED->value) {
                        $paymentRows[] = [
                            'order_id' => $orderId,
                            'amount' => $order['total'],
                            'method' => $order['payment_method'],
                            'shift_id' => $shiftId,
                            'terminal_session_id' => null,
                            'created_at' => $orderTimestamp,
                            'updated_at' => $orderTimestamp,
                        ];
                    }
                }

                $this->insertChunked('order_items', $itemRows);
                $importedItemsCount += count($itemRows);

                $this->insertChunked('payments', $paymentRows);
                $importedPaymentsCount += count($paymentRows);
            });

            if ($onDayProcessed !== null) {
                $onDayProcessed();
            }
        }

        // Insert any remaining new customers from «العملاء» who had no orders.
        if ($pendingNewCustomers !== []) {
            DB::transaction(function () use ($pendingNewCustomers, &$createdCustomerIds): void {
                $rows = [];
                $phones = [];
                foreach ($pendingNewCustomers as $cust) {
                    $custTimestamp = HistoryImportHelper::cairoToAppTimestamp($cust['first_order_date']);
                    $rows[] = [
                        'name' => $cust['name'],
                        'phone' => $cust['phone'],
                        'has_whatsapp' => $cust['has_whatsapp'],
                        'address' => $cust['address'],
                        'region' => $cust['region'],
                        'delivery_cost' => 0,
                        'created_at' => $custTimestamp,
                        'updated_at' => $custTimestamp,
                    ];
                    $phones[] = $cust['phone'];
                }

                $insertedCustIds = $this->insertCustomersAndReturnIds($rows, $phones);
                foreach ($insertedCustIds as $custId) {
                    $createdCustomerIds[] = $custId;
                }
            });
        }

        $runId = Carbon::now(HistoryImportHelper::TIMEZONE)->format('Ymd-His').'-'.Str::lower(Str::random(6));
        $sha256 = hash_file('sha256', $filePath) ?: '';

        $runLog = [
            'run_id' => $runId,
            'created_at' => Carbon::now(HistoryImportHelper::TIMEZONE)->toIso8601String(),
            'file' => $filePath,
            'file_sha256' => $sha256,
            'user_id' => $userId,
            'counts' => [
                'orders' => $importedOrdersCount,
                'skipped_orders' => $skippedOrdersCount,
                'items' => $importedItemsCount,
                'payments' => $importedPaymentsCount,
                'shifts' => count($createdShiftIds),
                'created_customers' => count($createdCustomerIds),
                'matched_customers' => $validated->matchedCustomersCount,
                'created_products' => count($createdProducts['product_ids']),
            ],
            'date_range' => [
                'from' => $validated->dateFrom,
                'to' => $validated->dateTo,
            ],
            'shift_ids' => $createdShiftIds,
            'reused_shift_order_ids' => $reusedShiftOrderIds,
            'order_ids' => $createdOrderIds,
            'created_customer_ids' => $createdCustomerIds,
            'created_product_ids' => $createdProducts['product_ids'],
            'created_category_id' => $createdProducts['category_id'],
            'pushed_at' => null,
            'rolled_back_at' => null,
        ];

        $logPath = HistoryImportHelper::writeRunLog($runId, $runLog);
        $runLog['log_path'] = $logPath;

        return $runLog;
    }

    /**
     * Create one inactive legacy consumable product per unmatched name.
     *
     * @param  list<array{key: string, name: string, price: float, cost: float, barcode: ?string}>  $specs
     * @return array{product_ids: list<int>, ids_by_key: array<string, int>, category_id: ?int}
     */
    private function createMissingProducts(array $specs): array
    {
        $productIds = [];
        $idsByKey = [];
        $createdCategoryId = null;

        DB::transaction(function () use ($specs, &$productIds, &$idsByKey, &$createdCategoryId): void {
            $category = Category::query()->where('name', HistoryImportHelper::LEGACY_CATEGORY)->orderBy('id')->first();
            if ($category === null) {
                $category = Category::query()->create(['name' => HistoryImportHelper::LEGACY_CATEGORY]);
                $createdCategoryId = $category->id;
            }

            foreach ($specs as $spec) {
                $product = Product::query()->create([
                    'category_id' => $category->id,
                    'name' => $spec['name'],
                    'barcode' => $this->usableBarcode($spec['barcode']),
                    'price' => $spec['price'],
                    'cost' => $spec['cost'],
                    'min_stock' => 0,
                    'type' => ProductType::Consumable,
                    'unit' => 'piece',
                    'legacy' => true,
                    'is_active' => false,
                ]);

                $productIds[] = $product->id;
                $idsByKey[$spec['key']] = $product->id;
            }
        });

        return ['product_ids' => $productIds, 'ids_by_key' => $idsByKey, 'category_id' => $createdCategoryId];
    }

    /** A file barcode is kept only when no existing product uses it as barcode, SKU or extra barcode. */
    private function usableBarcode(?string $barcode): ?string
    {
        $barcode = ProductBarcode::normalize($barcode);
        if ($barcode === null) {
            return null;
        }

        $used = DB::table('products')->where('barcode', $barcode)->orWhere('sku', $barcode)->exists()
            || DB::table('product_barcodes')->where('barcode', $barcode)->exists();

        return $used ? null : $barcode;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $phones
     * @return array<string, int>
     */
    private function insertCustomersAndReturnIds(array $rows, array $phones): array
    {
        $maxIdBefore = (int) (DB::table('customers')->max('id') ?? 0);
        $this->insertChunked('customers', $rows);

        $map = [];
        foreach (array_chunk($phones, 500) as $chunk) {
            $inserted = DB::table('customers')
                ->where('id', '>', $maxIdBefore)
                ->whereIn('phone', $chunk)
                ->get(['id', 'phone']);

            foreach ($inserted as $row) {
                $map[(string) $row->phone] = (int) $row->id;
            }
        }

        return $map;
    }

    /**
     * @param  list<string>  $uuids
     * @return array<string, bool>
     */
    private function pluckExistingOrderUuids(array $uuids): array
    {
        $existing = [];
        foreach (array_chunk($uuids, 500) as $chunk) {
            foreach (DB::table('orders')->whereIn('uuid', $chunk)->pluck('uuid') as $uuid) {
                $existing[(string) $uuid] = true;
            }
        }

        return $existing;
    }

    /**
     * @param  list<string>  $uuids
     * @return array<string, int>
     */
    private function pluckOrderIdsByUuid(array $uuids): array
    {
        $map = [];
        foreach (array_chunk($uuids, 500) as $chunk) {
            foreach (DB::table('orders')->whereIn('uuid', $chunk)->get(['id', 'uuid']) as $row) {
                $map[(string) $row->uuid] = (int) $row->id;
            }
        }

        return $map;
    }

    private function maxOrderNumberForShift(int $shiftId): int
    {
        $max = 0;
        $numbers = DB::table('orders')->where('shift_id', $shiftId)->pluck('order_number');
        foreach ($numbers as $num) {
            if (is_numeric($num)) {
                $max = max($max, (int) $num);
            }
        }

        return $max;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function insertChunked(string $table, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $colCount = max(1, count($rows[0]));
        $chunkSize = DB::getDriverName() === 'sqlite'
            ? max(1, min(500, intdiv(800, $colCount)))
            : 500;

        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }
}
