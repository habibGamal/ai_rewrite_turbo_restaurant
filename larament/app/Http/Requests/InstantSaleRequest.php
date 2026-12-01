<?php

namespace App\Http\Requests;

use App\Orders\PaymentMethodCatalog;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class InstantSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'client_uuid' => ['required', 'uuid'],
            'type' => ['required', 'string', 'exists:order_types,code'],
            ...self::itemRules('items'),
            'discount' => ['nullable', 'array'],
            'discount.value' => ['required_with:discount', 'numeric', 'min:0'],
            'discount.type' => ['required_with:discount', 'in:percent,value'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'held_sale_id' => ['nullable', 'integer'],
            'order_notes' => ['nullable', 'string', 'max:1000'],
            ...self::tenderRules(),
            'print' => ['boolean'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $tenders = $this->input('tenders');

                if (! is_array($tenders)) {
                    return;
                }

                $type = $this->input('type');
                $orderTypeCode = is_string($type) ? $type : null;

                app(PaymentMethodCatalog::class)->validateTenderAmounts($validator, $tenders, $orderTypeCode, 'tenders.');
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tenders.*.numeric' => 'مبلغ الدفع يجب أن يكون رقمًا',
            'tenders.*.min' => 'مبلغ الدفع يجب أن يكون أكبر من أو يساوي صفر',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function itemRules(string $key, string $presence = 'required'): array
    {
        return [
            $key => [$presence, 'array', 'min:1'],
            $key.'.*.product_id' => ['required', 'integer', 'exists:products,id'],
            $key.'.*.quantity' => ['required', 'numeric', 'min:0.001'],
            $key.'.*.notes' => ['nullable', 'string', 'max:500'],
            $key.'.*.item_discount' => ['nullable', 'numeric', 'min:0'],
            $key.'.*.item_discount_type' => ['nullable', 'string', 'in:percent,value'],
            $key.'.*.item_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function tenderRules(): array
    {
        return [
            'tenders' => ['present', 'array'],
            'tenders.*' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function lines(array $items): array
    {
        return array_values(array_map(fn (array $line): array => array_intersect_key($line, array_flip([
            'product_id', 'quantity', 'notes', 'item_discount', 'item_discount_type', 'item_discount_percent',
        ])), $items));
    }

    /**
     * @param  array<string, mixed>|null  $tenders
     * @return array<string, float>
     */
    public static function tenders(?array $tenders): array
    {
        $kept = [];
        foreach ($tenders ?? [] as $method => $rawAmount) {
            $amount = (float) $rawAmount;
            if ($amount > 0) {
                $kept[(string) $method] = $amount;
            }
        }

        return $kept;
    }

    /**
     * Whether any line carries its own discount (amount or percent).
     *
     * @param  array<int, mixed>  $items
     */
    public static function hasLineDiscount(array $items): bool
    {
        foreach ($items as $item) {
            if (is_array($item) && ((float) ($item['item_discount'] ?? 0) > 0 || (float) ($item['item_discount_percent'] ?? 0) > 0)) {
                return true;
            }
        }

        return false;
    }
}
