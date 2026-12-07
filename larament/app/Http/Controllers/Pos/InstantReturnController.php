<?php

namespace App\Http\Controllers\Pos;

use App\Enums\OptionalFeature;
use App\Exceptions\OrderException;
use App\Http\Controllers\Controller;
use App\Http\Requests\InstantSaleRequest;
use App\Models\Order;
use App\Models\User;
use App\Orders\Behaviors\InstantSaleBehavior;
use App\Orders\OrderTypeCatalog;
use App\Orders\PaymentMethodCatalog;
use App\Services\FeatureService;
use App\Services\Orders\Instant\DirectReturnService;
use App\Services\Orders\Instant\InstantReturnService;
use App\Services\Orders\ReturnRules;
use App\Services\PrintService;
use App\Services\ShiftService;
use App\Terminals\TerminalSeparation;
use App\Terminals\TerminalSessionResolver;
use App\Terminals\UserTerminalLock;
use Illuminate\Contracts\Validation\Validator as ValidationValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * F10 on the instant-sale screen: return lines of a completed sale, with an
 * optional exchange sold in the same transaction.
 */
class InstantReturnController extends Controller
{
    /**
     * One match opens the receipt; several (the same receipt number in other
     * shifts) come back as a short list for the cashier to pick from.
     */
    public function lookup(Request $request, InstantReturnService $returns, ShiftService $shifts, ReturnRules $rules): JsonResponse
    {
        app(FeatureService::class)->abortUnlessEnabled(OptionalFeature::RETURNS, 404);

        $user = $this->authorizeReturns($request);
        $validated = $request->validate(['number' => ['required', 'string', 'max:32']]);
        $shiftId = $this->shift($shifts);

        $found = $returns->candidates($validated['number'], $shiftId);
        $separation = app(TerminalSeparation::class);
        $candidates = array_values(array_filter(
            $found,
            fn (Order $order): bool => UserTerminalLock::allowsOrder($user, $order) && $separation->canAct($order),
        ));

        if ($candidates === [] && $found !== []) {
            $first = $found[0];
            $message = ! UserTerminalLock::allowsOrder($user, $first)
                ? UserTerminalLock::denialMessage($user)
                : $separation->denialMessage($first);

            return response()->json(['message' => $message], 403);
        }

        if ($candidates === []) {
            return response()->json(['message' => 'لا يوجد طلب مكتمل بهذا الرقم'], 404);
        }

        if (count($candidates) > 1) {
            return response()->json([
                'candidates' => array_map(fn (Order $order): array => $returns->candidatePayload($order, $shiftId), $candidates),
            ]);
        }

        $payload = $returns->payload($candidates[0]);
        $payload['max_days'] = $rules->maxDays();
        $payload['age_blocked'] = $payload['too_old'] && ! $rules->canReturnAnyAge($request->user());

        return response()->json(['order' => $payload]);
    }

    public function store(Request $request, InstantReturnService $returns, ShiftService $shifts, ReturnRules $rules): JsonResponse
    {
        app(FeatureService::class)->abortUnlessEnabled(OptionalFeature::RETURNS, 404);

        $validator = Validator::make($request->all(), [
            'order_id' => ['required', 'integer', 'exists:orders,id'],
            'reason' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.order_item_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.restocked' => ['sometimes', 'boolean'],
            'exchange' => ['nullable', 'array'],
            'exchange.client_uuid' => ['required_with:exchange', 'uuid'],
            'exchange.type' => ['required_with:exchange', 'string', 'exists:order_types,code'],
            ...InstantSaleRequest::itemRules('exchange.items', 'required_with:exchange'),
            ...InstantSaleRequest::tenderRules(),
            'refund_method' => ['nullable', 'string'],
            'print' => ['nullable', 'boolean'],
        ], [
            'tenders.*.numeric' => 'مبلغ الدفع يجب أن يكون رقمًا',
            'tenders.*.min' => 'مبلغ الدفع يجب أن يكون أكبر من أو يساوي صفر',
        ]);

        $validator->after(function (ValidationValidator $validator) use ($request): void {
            $catalog = app(PaymentMethodCatalog::class);
            $this->validateRefundMethod($validator, $request->input('refund_method'), $catalog);

            $tenders = $request->input('tenders');
            if (is_array($tenders)) {
                $exchangeType = data_get($request->input('exchange'), 'type');
                $orderTypeCode = is_string($exchangeType) ? $exchangeType : null;
                $catalog->validateTenderAmounts($validator, $tenders, $orderTypeCode, 'tenders.');
            }
        });

        $validated = $validator->validate();

        $user = $this->authorizeReturns($request);

        $damaged = collect($validated['items'])->contains(fn (array $line): bool => array_key_exists('restocked', $line) && ! $line['restocked']);
        abort_if($damaged && ! $rules->canSkipRestock($user), 403, 'غير مسموح لك بتسجيل مرتجع تالف');

        $exchange = null;
        if (! empty($validated['exchange']['items'])) {
            abort_unless($user->canSeeTab('type:'.$validated['exchange']['type']), 403);
            abort_if(InstantSaleRequest::hasLineDiscount($validated['exchange']['items']) && ! $user->canApplyDiscountOn((string) $validated['exchange']['type']), 403, 'غير مسموح لك بتطبيق خصم على هذا النوع من الطلبات');
            $exchange = [
                'client_uuid' => $validated['exchange']['client_uuid'],
                'type' => $validated['exchange']['type'],
                'items' => InstantSaleRequest::lines($validated['exchange']['items']),
            ];
        }

        $order = Order::query()->findOrFail($validated['order_id']);
        abort_unless(UserTerminalLock::allowsOrder($user, $order), 403, UserTerminalLock::denialMessage($user));
        $separation = app(TerminalSeparation::class);
        abort_unless($separation->canAct($order), 403, $separation->denialMessage($order));
        $rules->assertAgeAllowed($order, $user);

        $result = $returns->process(
            order: $order,
            lines: array_map(fn (array $line): array => [
                'order_item_id' => (int) $line['order_item_id'],
                'quantity' => (float) $line['quantity'],
                'restocked' => (bool) ($line['restocked'] ?? true),
            ], $validated['items']),
            reason: (string) ($validated['reason'] ?? ''),
            shiftId: $this->shift($shifts),
            userId: $user->id,
            tenders: InstantSaleRequest::tenders($validated['tenders'] ?? []),
            exchange: $exchange,
            refundMethod: filled($validated['refund_method'] ?? null) ? trim((string) $validated['refund_method']) : 'cash',
        );

        // The exchange is a new sale: print its receipt like any instant sale.
        if ($result['exchange'] !== null && $request->boolean('print', true)) {
            $exchangeOrder = $result['exchange']->order;
            try {
                app(PrintService::class)->printOrderReceipt($exchangeOrder->load(['items.product', 'user', 'customer', 'payments']));
            } catch (Throwable $e) {
                Log::warning('Exchange receipt failed to print', ['order_id' => $exchangeOrder->id, 'error' => $e->getMessage()]);
            }
        }

        return response()->json([
            'return' => ['id' => $result['return']->id, 'total_refund' => $result['refund']],
            'exchange_order' => $result['exchange']?->toArray(),
            'net' => $result['net'],
        ]);
    }

    public function storeDirect(Request $request, DirectReturnService $directReturns, ShiftService $shifts): JsonResponse
    {
        app(FeatureService::class)->abortUnlessEnabled(OptionalFeature::DIRECT_ITEM_RETURNS, 404);

        $user = $request->user();
        abort_unless($user instanceof User && $user->can(ReturnRules::DIRECT_RETURN), 403, 'غير مسموح لك بالمرتجع بدون فاتورة');

        $validator = Validator::make($request->all(), [
            'client_uuid' => ['required', 'uuid'],
            'type' => ['nullable', 'string', 'exists:order_types,code'],
            'reason' => ['nullable', 'string', 'max:255'],
            'refund_method' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.unit_price' => ['required', 'numeric', 'gt:0'],
        ], [
            'items.*.unit_price.gt' => 'سعر الرد للقطعة يجب أن يكون أكبر من صفر',
        ]);

        $validator->after(function (ValidationValidator $validator) use ($request): void {
            $this->validateRefundMethod($validator, $request->input('refund_method'), app(PaymentMethodCatalog::class));
        });

        $validated = $validator->validate();

        $deviceTerminalId = app(TerminalSessionResolver::class)->terminal()?->id;
        if ($deviceTerminalId !== null && ! UserTerminalLock::allowsTerminal($user, $deviceTerminalId)) {
            abort(403, UserTerminalLock::denialMessage($user));
        }

        $terminalId = $deviceTerminalId ?? UserTerminalLock::forUser($user);
        $orderType = filled($validated['type'] ?? null)
            ? trim((string) $validated['type'])
            : FeatureService::INSTANT_SALE_TYPE;

        abort_unless($user->canSeeTab('type:'.$orderType), 403, 'غير مسموح لك بهذا النوع من الطلبات');
        if (! app(OrderTypeCatalog::class)->behaviorFor($orderType) instanceof InstantSaleBehavior) {
            throw new OrderException('هذا النوع لا يدعم المرتجع المباشر');
        }

        $result = $directReturns->process(
            clientUuid: (string) $validated['client_uuid'],
            lines: array_map(fn (array $line): array => [
                'product_id' => (int) $line['product_id'],
                'quantity' => (float) $line['quantity'],
                'unit_price' => (float) $line['unit_price'],
            ], $validated['items']),
            reason: (string) ($validated['reason'] ?? ''),
            shiftId: $this->shift($shifts),
            userId: $user->id,
            refundMethod: filled($validated['refund_method'] ?? null) ? trim((string) $validated['refund_method']) : 'cash',
            orderType: $orderType,
            terminalId: $terminalId,
        );

        return response()->json([
            'return' => ['id' => $result['return']->id, 'total_refund' => $result['refund']],
            'exchange_order' => null,
            'net' => $result['net'],
            'duplicate' => $result['duplicate'],
        ]);
    }

    private function validateRefundMethod(ValidationValidator $validator, mixed $refundMethod, PaymentMethodCatalog $catalog): void
    {
        if (! is_string($refundMethod) || trim($refundMethod) === '') {
            return;
        }

        $reason = $catalog->rejectionReason(trim($refundMethod), null);
        if ($reason !== null) {
            $validator->errors()->add('refund_method', $reason);
        }
    }

    private function authorizeReturns(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can(ReturnRules::PERMISSION), 403, 'غير مسموح لك بإرجاع الطلبات');

        return $user;
    }

    private function shift(ShiftService $shifts): int
    {
        $shift = $shifts->getCurrentShift();

        if ($shift === null) {
            throw new OrderException('لا يوجد شيفت مفتوح');
        }

        return $shift->id;
    }
}
