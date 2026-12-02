<?php

namespace App\Orders;

use App\Models\PaymentMethod;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Collection;

final class PaymentMethodCatalog
{
    /** @var Collection<int, PaymentMethod>|null */
    private ?Collection $rows = null;

    /**
     * @return Collection<int, PaymentMethod>
     */
    public function all(): Collection
    {
        return $this->rows ??= PaymentMethod::query()
            ->with('orderTypes')
            ->ordered()
            ->get();
    }

    public function findByCode(string $code): ?PaymentMethod
    {
        $row = $this->all()->firstWhere('code', $code);

        return $row instanceof PaymentMethod ? $row : null;
    }

    /**
     * @return Collection<int, PaymentMethod>
     */
    public function active(): Collection
    {
        return $this->all()->where('is_active', true)->values();
    }

    /**
     * @return Collection<int, PaymentMethod>
     */
    public function forOrderType(string $orderTypeCode): Collection
    {
        return $this->active()
            ->filter(fn (PaymentMethod $method): bool => $method->isAvailableForOrderType($orderTypeCode))
            ->values();
    }

    public function labelFor(string $code): string
    {
        $method = $this->findByCode($code);

        return $method instanceof PaymentMethod ? $method->label : $code;
    }

    public function badgeColorFor(string $code): string
    {
        return match ($code) {
            PaymentMethod::CODE_CASH => 'success',
            PaymentMethod::CODE_CARD => 'info',
            PaymentMethod::CODE_TALABAT_CARD => 'warning',
            default => 'primary',
        };
    }

    /**
     * Format a collection of payment rows (each having a `method` attribute)
     * as a unique comma-separated list of Arabic labels.
     *
     * @param  \Illuminate\Support\Collection<int, mixed>  $payments
     */
    public function formatPaymentsSummary(\Illuminate\Support\Collection $payments): string
    {
        $summary = $payments
            ->pluck('method')
            ->map(fn (mixed $method): string => $this->labelFor((string) $method))
            ->unique()
            ->implode(', ');

        return $summary !== '' ? $summary : 'غير محدد';
    }

    /**
     * @return array<string, string>
     */
    public function options(): array
    {
        $options = [];

        foreach ($this->all() as $method) {
            $options[$method->code] = $method->label;
        }

        return $options;
    }

    public function isCash(string $code): bool
    {
        return $code === PaymentMethod::CODE_CASH;
    }

    public function rejectionReason(string $code, ?string $orderTypeCode): ?string
    {
        $method = $this->findByCode($code);

        if ($method === null) {
            return "طريقة الدفع ({$code}) غير معروفة";
        }

        if (! $method->is_active) {
            return "طريقة الدفع «{$method->label}» غير مفعلة";
        }

        if ($orderTypeCode !== null && ! $method->isAvailableForOrderType($orderTypeCode)) {
            return "طريقة الدفع «{$method->label}» غير متاحة لهذا النوع من الطلبات";
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $tenders
     */
    public function validateTenderAmounts(Validator $validator, array $tenders, ?string $orderTypeCode, string $keyPrefix = ''): void
    {
        foreach ($tenders as $code => $rawAmount) {
            if (! is_numeric($rawAmount) || (float) $rawAmount <= 0) {
                continue;
            }

            $methodCode = (string) $code;
            $reason = $this->rejectionReason($methodCode, $orderTypeCode);

            if ($reason !== null) {
                $validator->errors()->add($keyPrefix.$methodCode, $reason);
            }
        }
    }

    /**
     * @return list<array{code: string, label: string, sort_order: int, is_cash: bool, order_type_codes: list<string>}>
     */
    public function toPosProps(): array
    {
        return $this->active()
            ->map(fn (PaymentMethod $method): array => [
                'code' => $method->code,
                'label' => $method->label,
                'sort_order' => (int) $method->sort_order,
                'is_cash' => $method->isCash(),
                'order_type_codes' => $method->orderTypes->pluck('code')->map(fn (mixed $code): string => (string) $code)->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Build an ordered per-method summary covering every active method plus
     * any archived or unknown method with recorded activity in scope.
     *
     * @param  array<string, float|int|string>  $amountsByCode
     * @param  list<string>  $alsoIncludeCodes
     * @return list<array{code: string, label: string, amount: float, is_cash: bool, is_active: bool}>
     */
    public function summarizeAmounts(array $amountsByCode, array $alsoIncludeCodes = []): array
    {
        $amounts = [];
        foreach ($amountsByCode as $code => $amount) {
            $amounts[(string) $code] = round((float) $amount, 2);
        }

        $extraSet = array_flip($alsoIncludeCodes);
        $seen = [];
        $result = [];

        foreach ($this->all() as $method) {
            $hasActivity = array_key_exists($method->code, $amounts) || isset($extraSet[$method->code]);
            if (! $method->is_active && ! $hasActivity) {
                continue;
            }

            $result[] = [
                'code' => $method->code,
                'label' => $method->label,
                'amount' => round((float) ($amounts[$method->code] ?? 0.0), 2),
                'is_cash' => $method->isCash(),
                'is_active' => (bool) $method->is_active,
            ];
            $seen[$method->code] = true;
        }

        foreach (array_unique(array_merge(array_keys($amounts), $alsoIncludeCodes)) as $code) {
            $code = (string) $code;
            if (isset($seen[$code])) {
                continue;
            }

            $result[] = [
                'code' => $code,
                'label' => $code,
                'amount' => round((float) ($amounts[$code] ?? 0.0), 2),
                'is_cash' => $this->isCash($code),
                'is_active' => false,
            ];
            $seen[$code] = true;
        }

        return $result;
    }

    public function flush(): void
    {
        $this->rows = null;
    }
}
