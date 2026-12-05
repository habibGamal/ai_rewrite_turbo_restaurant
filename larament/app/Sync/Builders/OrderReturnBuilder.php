<?php

namespace App\Sync\Builders;

use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\Refund;
use App\Models\TerminalSession;
use App\Sync\Builders\Concerns\IgnoresKey;
use App\Sync\DocumentType;
use App\Sync\Payload;

class OrderReturnBuilder implements DocumentBuilder
{
    use IgnoresKey;

    public function type(): DocumentType
    {
        return DocumentType::OrderReturn;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function build(string $uuid): ?array
    {
        /** @var OrderReturn|null $orderReturn */
        $orderReturn = OrderReturn::query()
            ->with(['order', 'shift', 'items.product', 'items.orderItem.product', 'items.orderFee', 'items.orderEquipment', 'refunds'])
            ->where('uuid', $uuid)
            ->first();

        if (! $orderReturn) {
            return null;
        }

        $items = [];
        /** @var OrderReturnItem $item */
        foreach ($orderReturn->items as $item) {
            $orderItem = $item->orderItem;
            $items[] = [
                'kind' => $item->kind(),
                'order_item_uuid' => $orderItem ? $orderItem->getAttribute('uuid') : null,
                'product_uuid' => $item->resolvedProduct()?->getAttribute('uuid'),
                'order_fee_uuid' => $item->orderFee?->getAttribute('uuid'),
                'order_equipment_uuid' => $item->orderEquipment?->getAttribute('uuid'),
                'quantity' => Payload::qty($item->quantity),
                'refund_amount' => Payload::money($item->refund_amount),
                'default_unit_price' => $item->default_unit_price !== null ? Payload::money($item->default_unit_price) : null,
                'unit_price' => $item->unit_price !== null ? Payload::money($item->unit_price) : null,
                'restocked' => (bool) $item->restocked,
            ];
        }

        $refunds = [];
        /** @var Refund $refund */
        foreach ($orderReturn->refunds as $refund) {
            $refunds[] = [
                'method' => (string) $refund->method,
                'amount' => Payload::money($refund->amount),
            ];
        }

        $order = $orderReturn->order;
        $shift = $orderReturn->shift;

        return [
            'is_direct' => $orderReturn->isDirect(),
            'order_uuid' => $order ? $order->getAttribute('uuid') : null,
            'order_type' => $orderReturn->order_type,
            'shift_uuid' => $shift ? $shift->getAttribute('uuid') : null,
            'terminal_session_uuid' => TerminalSession::uuidOf($orderReturn->getAttribute('terminal_session_id')),
            'business_date' => Payload::date($shift ? $shift->getAttribute('business_date') : null),
            'total_refund' => Payload::money($orderReturn->total_refund),
            'reason' => $orderReturn->reason,
            'reverse_stock' => (bool) $orderReturn->reverse_stock,
            'is_exchange' => $orderReturn->exchange_order_id !== null,
            'items' => $items,
            'refunds' => $refunds,
        ];
    }
}
