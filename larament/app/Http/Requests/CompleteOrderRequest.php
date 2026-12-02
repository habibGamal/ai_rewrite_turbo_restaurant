<?php

namespace App\Http\Requests;

use App\Models\Order;
use App\Orders\PaymentMethodCatalog;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class CompleteOrderRequest extends FormRequest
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
        $rules = [
            'print' => ['boolean'],
        ];

        foreach ($this->incomingTenderKeys() as $key) {
            $rules[$key] = ['nullable', 'numeric', 'min:0'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $catalog = app(PaymentMethodCatalog::class);
        $messages = [];

        foreach ($this->incomingTenderKeys() as $key) {
            $label = $catalog->labelFor($key);
            $messages[$key.'.numeric'] = "مبلغ {$label} يجب أن يكون رقمًا";
            $messages[$key.'.min'] = "مبلغ {$label} يجب أن يكون أكبر من أو يساوي صفر";
        }

        return $messages;
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $order = $this->route('order');
                $orderTypeCode = $order instanceof Order ? (string) $order->type : null;
                $tenders = [];

                foreach ($this->incomingTenderKeys() as $key) {
                    $tenders[$key] = $this->input($key);
                }

                app(PaymentMethodCatalog::class)->validateTenderAmounts($validator, $tenders, $orderTypeCode);
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'print' => $this->boolean('print'),
        ]);
    }

    /**
     * @return list<string>
     */
    private function incomingTenderKeys(): array
    {
        $ignored = ['print', '_token', '_method'];

        return array_values(array_filter(
            array_map(fn (int|string $key): string => (string) $key, array_keys($this->all())),
            fn (string $key): bool => $key !== '' && ! in_array($key, $ignored, true),
        ));
    }
}
