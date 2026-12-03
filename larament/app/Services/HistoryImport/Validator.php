<?php

namespace App\Services\HistoryImport;

use App\Enums\OrderBehavior;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\OrderTypeRow;
use App\Models\PaymentMethod;
use App\Orders\OrderTypeCatalog;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

final class Validator
{
    public function __construct(
        private readonly OrderTypeCatalog $orderTypes,
        private readonly ProductMatcher $matcher,
    ) {}

    public function validate(WorkbookData $workbook, bool $createMissing = false): ValidatedImport
    {
        $errors = $workbook->structureErrors;

        $this->matcher->resetUnmatched();
        $mappingErrors = $this->matcher->loadMappings($workbook->mappings);
        array_push($errors, ...$mappingErrors);

        // Build existing customers lookup by normalized phone (never modified on import).
        $existingCustomersByPhone = $this->loadExistingCustomersByPhone();
        $matchedCustomerPhones = [];

        // Parse and validate «العملاء».
        $sheetCustomers = [];
        foreach ($workbook->customers as $row) {
            $rowNum = $row['row'];
            $phoneRes = HistoryImportHelper::parsePhone($row['phone']);
            $phone = $phoneRes['value'];

            if ($phone !== null && isset($existingCustomersByPhone[$phone])) {
                $matchedCustomerPhones[$phone] = true;
            }

            if (! $phoneRes['ok'] || $phone === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_CUSTOMERS,
                    $rowNum,
                    'رقم الهاتف',
                    'رقم الهاتف غير صالح؛ يجب أن يتكون من 7 إلى 20 رقمًا.',
                );
            }

            $name = HistoryImportHelper::scalarToString($row['name']);
            if ($name === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_CUSTOMERS,
                    $rowNum,
                    'الاسم',
                    'اسم العميل مطلوب.',
                );
            } elseif (mb_strlen($name, 'UTF-8') > 255) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_CUSTOMERS,
                    $rowNum,
                    'الاسم',
                    'اسم العميل يجب ألا يتجاوز 255 حرفًا.',
                );
            }

            $hasWhatsapp = false;
            $rawWhatsapp = HistoryImportHelper::scalarToString($row['has_whatsapp']);
            if ($rawWhatsapp !== null) {
                $normWa = HistoryImportHelper::normalizeArabic($rawWhatsapp);
                if ($normWa === 'نعم') {
                    $hasWhatsapp = true;
                } elseif ($normWa === 'لا') {
                    $hasWhatsapp = false;
                } else {
                    $errors[] = new ImportError(
                        HistoryImportHelper::SHEET_CUSTOMERS,
                        $rowNum,
                        'لديه واتساب',
                        'قيمة «لديه واتساب» يجب أن تكون «نعم» أو «لا».',
                    );
                }
            }

            if ($phone !== null && $name !== null && mb_strlen($name, 'UTF-8') <= 255) {
                $address = HistoryImportHelper::scalarToString($row['address']);
                $region = HistoryImportHelper::scalarToString($row['region']);

                if (! isset($sheetCustomers[$phone])) {
                    $sheetCustomers[$phone] = [
                        'phone' => $phone,
                        'name' => $name,
                        'address' => $address,
                        'region' => $region,
                        'has_whatsapp' => $hasWhatsapp,
                    ];
                }
            }
        }

        // Order type lookup (exact & normalized labels) + web behavior rejection.
        $this->orderTypes->flush();
        $webCodes = array_flip($this->orderTypes->codesWithBehavior([
            OrderBehavior::WEB_DELIVERY,
            OrderBehavior::WEB_TAKEAWAY,
        ]));

        /** @var array<string, OrderTypeRow> $orderTypesByLabel */
        $orderTypesByLabel = [];
        /** @var array<string, OrderTypeRow> $orderTypesByNormalized */
        $orderTypesByNormalized = [];
        foreach ($this->orderTypes->all() as $typeRow) {
            $label = trim($typeRow->label);
            $orderTypesByLabel[$label] = $typeRow;
            $orderTypesByNormalized[HistoryImportHelper::normalizeArabic($label)] = $typeRow;
        }

        $todayStartCairo = Carbon::today(HistoryImportHelper::TIMEZONE);

        // Validate «الطلبات».
        $seenOrderNumbers = [];
        $parsedOrders = [];

        $totalOrdersInFile = 0;
        foreach ($workbook->orders as $row) {
            $totalOrdersInFile++;
            $rowNum = $row['row'];
            $oldNumber = HistoryImportHelper::scalarToString($row['old_number']);

            if ($oldNumber === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ORDERS,
                    $rowNum,
                    'رقم الطلب القديم',
                    'حقل «رقم الطلب القديم» مطلوب.',
                );
            } elseif (isset($seenOrderNumbers[$oldNumber])) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ORDERS,
                    $rowNum,
                    'رقم الطلب القديم',
                    "رقم الطلب القديم «{$oldNumber}» مكرر في الملف.",
                );
            } else {
                $seenOrderNumbers[$oldNumber] = $rowNum;
            }

            $date = HistoryImportHelper::parseCairoDateTime($row['date']);
            if ($date === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ORDERS,
                    $rowNum,
                    'تاريخ الطلب',
                    'تاريخ الطلب غير صالح؛ الصيغة المطلوبة سنة-شهر-يوم ساعة:دقيقة.',
                );
            } elseif ($date->greaterThanOrEqualTo($todayStartCairo)) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ORDERS,
                    $rowNum,
                    'تاريخ الطلب',
                    'تاريخ الطلب يجب أن يكون قبل اليوم.',
                );
            }

            $typeCode = null;
            $typeLabel = HistoryImportHelper::scalarToString($row['type_label']);
            if ($typeLabel === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ORDERS,
                    $rowNum,
                    'نوع الطلب',
                    'حقل «نوع الطلب» مطلوب.',
                );
            } else {
                $matchedType = $orderTypesByLabel[$typeLabel]
                    ?? $orderTypesByNormalized[HistoryImportHelper::normalizeArabic($typeLabel)]
                    ?? null;

                if ($matchedType === null) {
                    $errors[] = new ImportError(
                        HistoryImportHelper::SHEET_ORDERS,
                        $rowNum,
                        'نوع الطلب',
                        "نوع الطلب «{$typeLabel}» غير موجود في النظام.",
                    );
                } elseif (isset($webCodes[$matchedType->code])) {
                    $errors[] = new ImportError(
                        HistoryImportHelper::SHEET_ORDERS,
                        $rowNum,
                        'نوع الطلب',
                        'لا يُسمح باستيراد طلبات الموقع الإلكتروني.',
                    );
                } else {
                    $typeCode = $matchedType->code;
                }
            }

            $status = OrderStatus::COMPLETED->value;
            $rawStatus = HistoryImportHelper::scalarToString($row['status_label']);
            if ($rawStatus !== null) {
                $normStatus = HistoryImportHelper::normalizeArabic($rawStatus);
                if ($normStatus === 'مكتمل') {
                    $status = OrderStatus::COMPLETED->value;
                } elseif (in_array($normStatus, ['ملغي', 'ملغى'], true)) {
                    $status = OrderStatus::CANCELLED->value;
                } else {
                    $errors[] = new ImportError(
                        HistoryImportHelper::SHEET_ORDERS,
                        $rowNum,
                        'الحالة',
                        'حالة الطلب يجب أن تكون «مكتمل» أو «ملغى».',
                    );
                }
            }

            $phoneRes = HistoryImportHelper::parsePhone($row['customer_phone']);
            $customerPhone = $phoneRes['value'];
            if (! $phoneRes['ok']) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ORDERS,
                    $rowNum,
                    'رقم هاتف العميل',
                    'رقم هاتف العميل غير صالح؛ يجب أن يتكون من 7 إلى 20 رقمًا.',
                );
            }

            $orderCustomerName = HistoryImportHelper::scalarToString($row['customer_name']);
            if ($orderCustomerName !== null && mb_strlen($orderCustomerName, 'UTF-8') > 255) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ORDERS,
                    $rowNum,
                    'اسم العميل',
                    'اسم العميل يجب ألا يتجاوز 255 حرفًا.',
                );
            }

            $discount = $this->validateOptionalNonNegativeNumber(
                $row['discount'],
                HistoryImportHelper::SHEET_ORDERS,
                $rowNum,
                'الخصم',
                $errors,
            );
            $tax = $this->validateOptionalNonNegativeNumber(
                $row['tax'],
                HistoryImportHelper::SHEET_ORDERS,
                $rowNum,
                'الضريبة',
                $errors,
            );
            $service = $this->validateOptionalNonNegativeNumber(
                $row['service'],
                HistoryImportHelper::SHEET_ORDERS,
                $rowNum,
                'الخدمة أو رسوم التوصيل',
                $errors,
            );

            $totalRaw = HistoryImportHelper::scalarToString($row['total']);
            $total = HistoryImportHelper::parseNumber($row['total']);
            if ($totalRaw === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ORDERS,
                    $rowNum,
                    'الإجمالي',
                    'حقل «الإجمالي» مطلوب.',
                );
                $total = null;
            } elseif ($total === null || $total < 0) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ORDERS,
                    $rowNum,
                    'الإجمالي',
                    'قيمة «الإجمالي» يجب أن تكون رقمًا أكبر من أو يساوي صفر.',
                );
                $total = null;
            }

            $paymentMethod = PaymentMethod::CODE_CASH;
            $rawMethod = HistoryImportHelper::scalarToString($row['payment_method']);
            if ($rawMethod !== null) {
                $normMethod = HistoryImportHelper::normalizeArabic($rawMethod);
                if ($normMethod === 'نقدي') {
                    $paymentMethod = PaymentMethod::CODE_CASH;
                } elseif ($normMethod === 'بطاقه') {
                    $paymentMethod = PaymentMethod::CODE_CARD;
                } else {
                    $errors[] = new ImportError(
                        HistoryImportHelper::SHEET_ORDERS,
                        $rowNum,
                        'طريقة الدفع',
                        'طريقة الدفع يجب أن تكون «نقدي» أو «بطاقة».',
                    );
                }
            }

            $notes = HistoryImportHelper::scalarToString($row['notes']);

            if ($oldNumber !== null && ! isset($parsedOrders[$oldNumber])) {
                $parsedOrders[$oldNumber] = [
                    'row' => $rowNum,
                    'old_number' => $oldNumber,
                    'date' => $date,
                    'type_code' => $typeCode,
                    'status' => $status,
                    'customer_phone' => $customerPhone,
                    'customer_name' => $orderCustomerName,
                    'discount' => $discount,
                    'tax' => $tax,
                    'service' => $service,
                    'total' => $total,
                    'payment_method' => $paymentMethod,
                    'notes' => $notes,
                ];
            }
        }

        // Validate «أصناف الطلبات» and group by old order number.
        $itemsByOrder = [];
        $totalItemsCount = 0;

        foreach ($workbook->items as $row) {
            $rowNum = $row['row'];
            $totalItemsCount++;

            $oldOrderNumber = HistoryImportHelper::scalarToString($row['old_order_number']);
            if ($oldOrderNumber === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ITEMS,
                    $rowNum,
                    'رقم الطلب القديم',
                    'حقل «رقم الطلب القديم» مطلوب.',
                );
            } elseif (! isset($seenOrderNumbers[$oldOrderNumber])) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ITEMS,
                    $rowNum,
                    'رقم الطلب القديم',
                    "رقم الطلب القديم «{$oldOrderNumber}» غير موجود في ورقة «الطلبات».",
                );
            }

            $barcode = HistoryImportHelper::scalarToString($row['barcode']);
            $productName = HistoryImportHelper::scalarToString($row['product_name']);
            if ($productName === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ITEMS,
                    $rowNum,
                    'اسم الصنف',
                    'حقل «اسم الصنف» مطلوب.',
                );
            }

            $qtyRaw = HistoryImportHelper::scalarToString($row['quantity']);
            $qty = HistoryImportHelper::parseNumber($row['quantity']);
            if ($qtyRaw === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ITEMS,
                    $rowNum,
                    'الكمية',
                    'حقل «الكمية» مطلوب.',
                );
                $qty = null;
            } elseif ($qty === null || $qty <= 0) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ITEMS,
                    $rowNum,
                    'الكمية',
                    'الكمية يجب أن تكون رقمًا أكبر من صفر.',
                );
                $qty = null;
            }

            $priceRaw = HistoryImportHelper::scalarToString($row['price']);
            $price = HistoryImportHelper::parseNumber($row['price']);
            if ($priceRaw === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ITEMS,
                    $rowNum,
                    'سعر الوحدة',
                    'حقل «سعر الوحدة» مطلوب.',
                );
                $price = null;
            } elseif ($price === null || $price < 0) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ITEMS,
                    $rowNum,
                    'سعر الوحدة',
                    'سعر الوحدة يجب أن يكون رقمًا أكبر من أو يساوي صفر.',
                );
                $price = null;
            }

            $itemDiscount = $this->validateOptionalNonNegativeNumber(
                $row['item_discount'],
                HistoryImportHelper::SHEET_ITEMS,
                $rowNum,
                'خصم الصنف',
                $errors,
            );

            $costRaw = HistoryImportHelper::scalarToString($row['cost']);
            $explicitCost = null;
            if ($costRaw !== null) {
                $parsedCost = HistoryImportHelper::parseNumber($row['cost']);
                if ($parsedCost === null || $parsedCost < 0) {
                    $errors[] = new ImportError(
                        HistoryImportHelper::SHEET_ITEMS,
                        $rowNum,
                        'تكلفة الوحدة',
                        'تكلفة الوحدة يجب أن تكون رقمًا أكبر من أو يساوي صفر.',
                    );
                } else {
                    $explicitCost = $parsedCost;
                }
            }

            $lineTotal = ($qty !== null && $price !== null && $itemDiscount !== null)
                ? round($qty * $price - $itemDiscount, 2)
                : 0.0;

            $matchedProduct = ($productName !== null || $barcode !== null)
                ? $this->matcher->matchItem($barcode, $productName, $lineTotal)
                : null;

            $itemNotes = HistoryImportHelper::scalarToString($row['notes']);

            $missingKey = null;
            if ($matchedProduct === null && $productName !== null) {
                $missingKey = $this->matcher->missingKey($productName);
                $orderDate = $oldOrderNumber !== null ? ($parsedOrders[$oldOrderNumber]['date'] ?? null) : null;
                $this->matcher->recordMissingLine(
                    $missingKey,
                    $productName,
                    $price,
                    $explicitCost,
                    $barcode,
                    $orderDate instanceof Carbon ? $orderDate->format('Y-m-d H:i:s') : '',
                );
            }

            if ($oldOrderNumber !== null) {
                $itemsByOrder[$oldOrderNumber][] = [
                    'product_id' => $matchedProduct !== null ? $matchedProduct['id'] : 0,
                    'quantity' => $qty ?? 0.0,
                    'price' => $price ?? 0.0,
                    // For an unmatched line without its own cost the average file cost is filled in below.
                    'cost' => $explicitCost ?? ($matchedProduct['cost'] ?? 0.0),
                    ...($missingKey !== null ? ['missing_key' => $missingKey, 'explicit_cost' => $explicitCost !== null] : []),
                    'item_discount' => $itemDiscount ?? 0.0,
                    'total' => $lineTotal,
                    'notes' => $itemNotes,
                    'valid_numbers' => $qty !== null && $price !== null && $itemDiscount !== null,
                ];
            }
        }

        // Order-level cross-checks and customer resolution.
        $existingOrderUuids = $this->loadExistingOrderUuids(array_keys($parsedOrders));
        $newCustomers = [];
        $validatedOrders = [];
        $businessDates = [];
        $salesPerMonth = [];
        $skippedOrdersCount = 0;

        // Walk the keys and free each parsed order and its item lines once they are
        // turned into a validated order, so the intermediate arrays shrink while
        // the result grows instead of both being held at full size.
        foreach (array_keys($parsedOrders) as $oldNo) {
            $order = $parsedOrders[$oldNo];
            $orderItems = $itemsByOrder[$oldNo] ?? [];
            unset($parsedOrders[$oldNo], $itemsByOrder[$oldNo]);
            foreach ($orderItems as &$missingItem) {
                if (isset($missingItem['missing_key'])) {
                    if ($createMissing && ! $missingItem['explicit_cost']) {
                        $missingItem['cost'] = $this->matcher->missingCost($missingItem['missing_key']);
                    }
                    unset($missingItem['explicit_cost']);
                    if (! $createMissing) {
                        unset($missingItem['missing_key']);
                    }
                }
            }
            unset($missingItem);
            if ($orderItems === []) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_ORDERS,
                    $order['row'],
                    'رقم الطلب القديم',
                    "الطلب رقم «{$oldNo}» لا يحتوي على أي أصناف في ورقة «أصناف الطلبات».",
                );
            } else {
                $allItemsNumeric = true;
                $linesSum = 0.0;
                $costSum = 0.0;

                foreach ($orderItems as $item) {
                    if (! $item['valid_numbers']) {
                        $allItemsNumeric = false;
                    }
                    $linesSum += $item['total'];
                    $costSum += $item['cost'] * $item['quantity'];
                }

                if ($allItemsNumeric && $order['total'] !== null && $order['discount'] !== null && $order['tax'] !== null && $order['service'] !== null) {
                    $expectedTotal = $linesSum - $order['discount'] + $order['tax'] + $order['service'];
                    if (round(abs($order['total'] - $expectedTotal), 4) > 1.0) {
                        $formattedExpected = number_format($expectedTotal, 2, '.', '');
                        $errors[] = new ImportError(
                            HistoryImportHelper::SHEET_ORDERS,
                            $order['row'],
                            'الإجمالي',
                            "إجمالي الطلب ({$order['total']}) لا يطابق مجموع الأصناف مطروحًا منه الخصم ومضافًا إليه الضريبة والخدمة ({$formattedExpected}) ضمن هامش جنيه واحد.",
                        );
                    }
                }
            }

            // Customer name availability check for new customers.
            $phone = $order['customer_phone'];
            $orderDateStr = $order['date']?->format('Y-m-d H:i:s');

            if ($phone !== null && isset($existingCustomersByPhone[$phone])) {
                $matchedCustomerPhones[$phone] = true;
            } elseif ($phone !== null && ! isset($existingCustomersByPhone[$phone])) {
                if (isset($sheetCustomers[$phone])) {
                    $cust = $sheetCustomers[$phone];
                    if (! isset($newCustomers[$phone])) {
                        $newCustomers[$phone] = [
                            'phone' => $phone,
                            'name' => $cust['name'],
                            'address' => $cust['address'],
                            'region' => $cust['region'],
                            'has_whatsapp' => $cust['has_whatsapp'],
                            'first_order_date' => $orderDateStr ?? Carbon::now(HistoryImportHelper::TIMEZONE)->format('Y-m-d H:i:s'),
                        ];
                    } elseif ($orderDateStr !== null && $orderDateStr < $newCustomers[$phone]['first_order_date']) {
                        $newCustomers[$phone]['first_order_date'] = $orderDateStr;
                    }
                } elseif ($order['customer_name'] === null) {
                    $errors[] = new ImportError(
                        HistoryImportHelper::SHEET_ORDERS,
                        $order['row'],
                        'اسم العميل',
                        "اسم العميل مطلوب للعميل الجديد صاحب الرقم «{$phone}».",
                    );
                } elseif (mb_strlen($order['customer_name'], 'UTF-8') <= 255) {
                    if (! isset($newCustomers[$phone])) {
                        $newCustomers[$phone] = [
                            'phone' => $phone,
                            'name' => $order['customer_name'],
                            'address' => null,
                            'region' => null,
                            'has_whatsapp' => false,
                            'first_order_date' => $orderDateStr ?? Carbon::now(HistoryImportHelper::TIMEZONE)->format('Y-m-d H:i:s'),
                        ];
                    } elseif ($orderDateStr !== null && $orderDateStr < $newCustomers[$phone]['first_order_date']) {
                        $newCustomers[$phone]['first_order_date'] = $orderDateStr;
                    }
                }
            }

            if ($order['date'] !== null) {
                $businessDate = $order['date']->format('Y-m-d');
                $month = $order['date']->format('Y-m');
                $businessDates[$businessDate] = true;

                if (! isset($salesPerMonth[$month])) {
                    $salesPerMonth[$month] = ['orders' => 0, 'sales' => 0.0];
                }
                $salesPerMonth[$month]['orders']++;
                if ($order['status'] === OrderStatus::COMPLETED->value && $order['total'] !== null) {
                    $salesPerMonth[$month]['sales'] = round($salesPerMonth[$month]['sales'] + $order['total'], 2);
                }
            } else {
                $businessDate = '';
            }

            $uuid = HistoryImportHelper::orderUuid($oldNo);
            $alreadyImported = isset($existingOrderUuids[$uuid]);
            if ($alreadyImported) {
                $skippedOrdersCount++;
            }

            $linesSum = 0.0;
            $costSum = 0.0;
            // Item lines are kept to a few keys (one small hash table each) and
            // reused in place, because large files hold hundreds of thousands of
            // lines; the line UUID and discount type are derived by the Writer.
            foreach ($orderItems as &$item) {
                $linesSum += $item['total'];
                $costSum += $item['cost'] * $item['quantity'];
                unset($item['valid_numbers']);
            }
            unset($item);
            $preparedItems = $orderItems;

            $orderTotal = $order['total'] ?? 0.0;
            $profit = $order['status'] === OrderStatus::COMPLETED->value
                ? round($orderTotal - $costSum, 2)
                : 0.0;

            $noteSuffix = "رقم الطلب في النظام السابق: {$oldNo}";
            $orderNotes = $order['notes'] !== null
                ? $order['notes']."\n".$noteSuffix
                : $noteSuffix;

            $validatedOrders[] = [
                'row' => $order['row'],
                'old_number' => $oldNo,
                'uuid' => $uuid,
                'date' => $orderDateStr ?? '',
                'business_date' => $businessDate,
                'type_code' => $order['type_code'] ?? '',
                'status' => $order['status'],
                'payment_status' => $order['status'] === OrderStatus::COMPLETED->value
                    ? PaymentStatus::FULL_PAID->value
                    : PaymentStatus::PENDING->value,
                'payment_method' => $order['payment_method'],
                'customer_phone' => $phone,
                'sub_total' => round($linesSum, 2),
                'discount' => round($order['discount'] ?? 0.0, 2),
                'tax' => round($order['tax'] ?? 0.0, 2),
                'service' => round($order['service'] ?? 0.0, 2),
                'total' => round($orderTotal, 2),
                'profit' => $profit,
                'notes' => $orderNotes,
                'already_imported' => $alreadyImported,
                'items' => $preparedItems,
            ];
        }

        // Also include unreferenced customers from «العملاء» who don't exist in DB yet.
        $dateKeys = array_keys($businessDates);
        sort($dateKeys);
        $dateFrom = $dateKeys !== [] ? $dateKeys[0] : null;
        $dateTo = $dateKeys !== [] ? $dateKeys[count($dateKeys) - 1] : null;
        $fallbackCustomerDate = $dateFrom !== null
            ? $dateFrom.' 00:00:00'
            : Carbon::now(HistoryImportHelper::TIMEZONE)->format('Y-m-d H:i:s');

        foreach ($sheetCustomers as $phone => $cust) {
            if (! isset($existingCustomersByPhone[$phone]) && ! isset($newCustomers[$phone])) {
                $newCustomers[$phone] = [
                    'phone' => $phone,
                    'name' => $cust['name'],
                    'address' => $cust['address'],
                    'region' => $cust['region'],
                    'has_whatsapp' => $cust['has_whatsapp'],
                    'first_order_date' => $fallbackCustomerDate,
                ];
            }
        }

        ksort($salesPerMonth);

        $liveShiftDates = $this->findLiveShiftDates($dateKeys);
        $unmatchedProducts = $this->matcher->unmatchedReport();

        return new ValidatedImport(
            orders: $validatedOrders,
            newCustomers: $newCustomers,
            existingCustomersByPhone: $existingCustomersByPhone,
            errors: $errors,
            unmatchedProducts: $unmatchedProducts,
            liveShiftDates: $liveShiftDates,
            totalOrdersInFile: $totalOrdersInFile,
            skippedOrdersCount: $skippedOrdersCount,
            totalItemsCount: $totalItemsCount,
            matchedCustomersCount: count($matchedCustomerPhones),
            dateFrom: $dateFrom,
            dateTo: $dateTo,
            salesPerMonth: $salesPerMonth,
            missingProducts: $createMissing ? $this->matcher->missingProductSpecs() : [],
            createMissing: $createMissing,
        );
    }

    /**
     * @param  list<ImportError>  $errors
     */
    private function validateOptionalNonNegativeNumber(
        mixed $raw,
        string $sheet,
        int $rowNum,
        string $column,
        array &$errors,
    ): ?float {
        $rawStr = HistoryImportHelper::scalarToString($raw);
        if ($rawStr === null) {
            return 0.0;
        }

        $parsed = HistoryImportHelper::parseNumber($raw);
        if ($parsed === null || $parsed < 0) {
            $errors[] = new ImportError(
                $sheet,
                $rowNum,
                $column,
                "قيمة «{$column}» يجب أن تكون رقمًا أكبر من أو يساوي صفر.",
            );

            return null;
        }

        return $parsed;
    }

    /**
     * @return array<string, int>
     */
    private function loadExistingCustomersByPhone(): array
    {
        $map = [];
        DB::table('customers')
            ->orderBy('id')
            ->select(['id', 'phone'])
            ->chunk(1000, function ($rows) use (&$map): void {
                foreach ($rows as $row) {
                    $parsed = HistoryImportHelper::parsePhone($row->phone);
                    if ($parsed['ok'] && $parsed['value'] !== null && ! isset($map[$parsed['value']])) {
                        $map[$parsed['value']] = (int) $row->id;
                    }
                }
            });

        return $map;
    }

    /**
     * @param  list<string>  $oldOrderNumbers
     * @return array<string, bool>
     */
    private function loadExistingOrderUuids(array $oldOrderNumbers): array
    {
        if ($oldOrderNumbers === []) {
            return [];
        }

        $uuids = array_map(
            fn (string $no): string => HistoryImportHelper::orderUuid($no),
            $oldOrderNumbers,
        );

        $existing = [];
        foreach (array_chunk($uuids, 500) as $chunk) {
            $found = DB::table('orders')->whereIn('uuid', $chunk)->pluck('uuid');
            foreach ($found as $uuid) {
                $existing[(string) $uuid] = true;
            }
        }

        return $existing;
    }

    /**
     * @param  list<string>  $dates
     * @return list<string>
     */
    private function findLiveShiftDates(array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $expectedShiftUuids = [];
        foreach ($dates as $date) {
            $expectedShiftUuids[$date] = HistoryImportHelper::shiftUuid($date);
        }

        $liveDates = [];
        foreach (array_chunk($dates, 200) as $chunk) {
            $shifts = DB::table('shifts')
                ->where(function ($query) use ($chunk): void {
                    $query->whereIn('business_date', $chunk)
                        ->orWhereIn(DB::raw('DATE(business_date)'), $chunk)
                        ->orWhereIn(DB::raw('DATE(start_at)'), $chunk);
                })
                ->get(['uuid', 'business_date', 'start_at']);

            foreach ($shifts as $shift) {
                $date = $shift->business_date
                    ? substr((string) $shift->business_date, 0, 10)
                    : substr((string) $shift->start_at, 0, 10);

                if ($date === '' || ! isset($expectedShiftUuids[$date])) {
                    continue;
                }

                if ($shift->uuid !== $expectedShiftUuids[$date]) {
                    $liveDates[$date] = true;
                }
            }
        }

        $result = array_keys($liveDates);
        sort($result);

        return $result;
    }
}
