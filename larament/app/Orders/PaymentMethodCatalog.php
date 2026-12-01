<?php

namespace App\Orders;

use App\Models\PaymentMethod;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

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

    public function find(string $code): PaymentMethod
    {
        $row = $this->findByCode($code);

        if (! $row instanceof PaymentMethod) {
            throw new InvalidArgumentException("Unknown payment method [{$code}].");
        }

        return $row;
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

    /**
     * @return array<string, string>
     */
    public function options(bool $onlyActive = false): array
    {
        $source = $onlyActive ? $this->active() : $this->all();
        $options = [];

        foreach ($source as $method) {
            $options[$method->code] = $method->label;
        }

        return $options;
    }

    public function isCash(string $code): bool
    {
        return $code === PaymentMethod::CODE_CASH;
    }

    public function flush(): void
    {
        $this->rows = null;
    }
}
