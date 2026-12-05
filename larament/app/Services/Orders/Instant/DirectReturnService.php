<?php

namespace App\Services\Orders\Instant;

use App\Enums\OptionalFeature;
use App\Enums\ProductType;
use App\Exceptions\OrderException;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\Product;
use App\Models\Refund;
use App\Orders\PaymentMethodCatalog;
use App\Services\FeatureService;
use App\Services\Orders\OrderStockConversionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Unreferenced barcode return ("مرتجع بدون فاتورة") from the Direct Sale screen.
 * Defaults each piece's refund value to the product's current sell price, allows
 * positive overrides, always restocks returned items, records tax = 0, and logs
 * default vs. final unit price for auditing.
 */
class DirectReturnService
{
    public function __construct(
        private readonly OrderStockConversionService $stockConversion,
        private readonly PaymentMethodCatalog $paymentMethods,
        private readonly FeatureService $features,
    ) {}

    /**
     * @param  list<array{product_id: int, quantity: float, unit_price?: float|null}>  $lines
     * @return array{return: OrderReturn, refund: float, net: float, duplicate: bool}
     */
    public function process(
        string $clientUuid,
        array $lines,
        string $reason,
        int $shiftId,
        int $userId,
        string $refundMethod = 'cash',
        string $orderType = FeatureService::INSTANT_SALE_TYPE,
        ?int $terminalId = null,
    ): array {
        shouldDayBeOpen();
        $this->features->assertEnabled(OptionalFeature::DIRECT_ITEM_RETURNS);

        $existing = $this->existing($clientUuid);
        if ($existing !== null) {
            return $existing;
        }

        if ($lines === []) {
            throw new OrderException('يجب تحديد صنف واحد على الأقل للإرجاع');
        }

        $methodCode = trim($refundMethod);
        $rejection = $this->paymentMethods->rejectionReason($methodCode, null);
        if ($rejection !== null) {
            throw new OrderException($rejection);
        }

        try {
            return DB::transaction(fn (): array => $this->processInTransaction(
                clientUuid: $clientUuid,
                lines: $lines,
                reason: $reason,
                shiftId: $shiftId,
                userId: $userId,
                methodCode: $methodCode,
                orderType: $orderType,
                terminalId: $terminalId,
            ));
        } catch (QueryException $e) {
            $existing = $this->existing($clientUuid);
            if ($existing !== null) {
                return $existing;
            }

            throw $e;
        }
    }

    /**
     * @param  list<array{product_id: int, quantity: float, unit_price?: float|null}>  $lines
     * @return array{return: OrderReturn, refund: float, net: float, duplicate: bool}
     */
    private function processInTransaction(
        string $clientUuid,
        array $lines,
        string $reason,
        int $shiftId,
        int $userId,
        string $methodCode,
        string $orderType,
        ?int $terminalId,
    ): array {
        $this->features->lockAndAssertEnabled(OptionalFeature::DIRECT_ITEM_RETURNS);

        $productIds = array_values(array_unique(array_map(
            fn (array $line): int => (int) $line['product_id'],
            $lines,
        )));

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $prepared = [];
        $restockLines = [];
        $modifiedPrices = [];

        foreach ($lines as $index => $line) {
            $productId = (int) $line['product_id'];
            $product = $products->get($productId);

            if (! $product instanceof Product) {
                throw new OrderException('الصنف غير موجود');
            }

            if (! $product->is_active) {
                throw new OrderException("الصنف «{$product->name}» غير نشط ولا يمكن إرجاعه");
            }

            if (! in_array($product->type, [ProductType::Consumable, ProductType::Manufactured], true)) {
                throw new OrderException("لا يمكن إرجاع الصنف «{$product->name}» من نقطة البيع");
            }

            $quantity = round((float) ($line['quantity'] ?? 0), 3);
            if ($quantity <= 0) {
                throw new OrderException('الكمية يجب أن تكون أكبر من صفر');
            }

            $defaultUnitPrice = round((float) $product->price, 2);
            $unitPrice = array_key_exists('unit_price', $line) && $line['unit_price'] !== null
                ? round((float) $line['unit_price'], 2)
                : $defaultUnitPrice;

            if ($unitPrice <= 0) {
                throw new OrderException("سعر الرد للصنف «{$product->name}» يجب أن يكون أكبر من صفر");
            }

            $refundAmount = round($quantity * $unitPrice, 2);
            if ($refundAmount <= 0) {
                throw new OrderException("مبلغ الاسترجاع للصنف «{$product->name}» يجب أن يكون أكبر من صفر");
            }

            if (abs($unitPrice - $defaultUnitPrice) > 0.004) {
                $modifiedPrices[] = [
                    'product_id' => $product->id,
                    'default_unit_price' => $defaultUnitPrice,
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                ];
            }

            $prepared[$index] = [
                'product' => $product,
                'quantity' => $quantity,
                'default_unit_price' => $defaultUnitPrice,
                'unit_price' => $unitPrice,
                'refund_amount' => $refundAmount,
            ];
            $restockLines[$index] = [
                'product' => $product,
                'quantity' => $quantity,
            ];
        }

        $totalRefund = round((float) array_sum(array_column($prepared, 'refund_amount')), 2);

        $orderReturn = OrderReturn::create([
            'client_uuid' => $clientUuid,
            'order_id' => null,
            'order_type' => $orderType,
            'user_id' => $userId,
            'shift_id' => $shiftId,
            'total_refund' => $totalRefund,
            'reason' => trim($reason) !== '' ? trim($reason) : 'مرتجع بدون فاتورة',
            'reverse_stock' => true,
        ]);

        $unitCosts = $this->stockConversion->restockDirectReturnItems($restockLines, $terminalId, $orderReturn);

        foreach ($prepared as $index => $item) {
            OrderReturnItem::create([
                'order_return_id' => $orderReturn->id,
                'order_item_id' => null,
                'product_id' => $item['product']->id,
                'quantity' => $item['quantity'],
                'refund_amount' => $item['refund_amount'],
                'default_unit_price' => $item['default_unit_price'],
                'unit_price' => $item['unit_price'],
                'unit_cost' => $unitCosts[$index] ?? round((float) $item['product']->cost, 4),
                'tax_amount' => 0,
                'restocked' => true,
            ]);
        }

        Refund::create([
            'order_return_id' => $orderReturn->id,
            'amount' => $totalRefund,
            'method' => $methodCode,
        ]);

        Log::info('Direct barcode return processed', [
            'return_id' => $orderReturn->id,
            'user_id' => $userId,
            'shift_id' => $shiftId,
            'terminal_id' => $terminalId,
            'order_type' => $orderType,
            'refund_method' => $methodCode,
            'total_refund' => $totalRefund,
            'modified_prices' => $modifiedPrices,
        ]);

        return [
            'return' => $orderReturn,
            'refund' => $totalRefund,
            'net' => -$totalRefund,
            'duplicate' => false,
        ];
    }

    /**
     * @return array{return: OrderReturn, refund: float, net: float, duplicate: bool}|null
     */
    private function existing(string $clientUuid): ?array
    {
        $orderReturn = OrderReturn::query()->where('client_uuid', $clientUuid)->first();

        if (! $orderReturn instanceof OrderReturn) {
            return null;
        }

        $refund = round((float) $orderReturn->total_refund, 2);

        return [
            'return' => $orderReturn,
            'refund' => $refund,
            'net' => -$refund,
            'duplicate' => true,
        ];
    }
}
