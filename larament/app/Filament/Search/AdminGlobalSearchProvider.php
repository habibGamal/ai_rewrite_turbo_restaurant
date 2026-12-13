<?php

namespace App\Filament\Search;

use App\Enums\ProductType;
use App\Filament\Components\Forms\ProductBarcodeSearch;
use App\Filament\Resources\Categories\CategoryResource;
use App\Filament\Resources\ConsumableProducts\ConsumableProductResource;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\PurchaseInvoices\PurchaseInvoiceResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Modules\Manufacturing\Filament\Resources\ManufacturedProducts\ManufacturedProductResource;
use App\Modules\Manufacturing\Filament\Resources\RawMaterialProducts\RawMaterialProductResource;
use App\Modules\ModuleScreens;
use App\Orders\OrderTypeCatalog;
use App\Support\AdminUi;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The admin panel's global search.
 *
 * For users on the old UI this is Filament's own provider, untouched. For users
 * on the new UI it searches the records people actually look for (products of
 * every type, orders, customers, suppliers, purchase invoices, categories,
 * users) and links each hit to a page the user can open.
 *
 * It follows the same rules as the screens themselves: the resource must be
 * open to the user (policy and module/feature gating) and each record must be
 * viewable or editable by them. Costs and profit are never shown.
 */
class AdminGlobalSearchProvider implements GlobalSearchProvider
{
    /** Hits per category. */
    public const LIMIT = 5;

    public function getResults(string $query): ?GlobalSearchResults
    {
        if (! AdminUi::usesNewUi()) {
            return app(DefaultGlobalSearchProvider::class)->getResults($query);
        }

        $term = trim($query);
        $results = GlobalSearchResults::make();

        if ($term === '') {
            return $results;
        }

        foreach ([
            'المنتجات' => $this->products($term),
            'الطلبات' => $this->orders($term),
            'العملاء' => $this->customers($term),
            'الموردون' => $this->suppliers($term),
            'فواتير الشراء' => $this->purchaseInvoices($term),
            'الفئات' => $this->categories($term),
            'المستخدمون' => $this->users($term),
        ] as $category => $hits) {
            if ($hits !== []) {
                $results->category($category, $hits);
            }
        }

        return $results;
    }

    /**
     * @return list<GlobalSearchResult>
     */
    private function products(string $term): array
    {
        /** @var array<string, class-string<resource>> $resources */
        $resources = array_filter([
            ProductType::Manufactured->value => ManufacturedProductResource::class,
            ProductType::RawMaterial->value => RawMaterialProductResource::class,
            ProductType::Consumable->value => ConsumableProductResource::class,
        ], fn (string $resource): bool => $this->isOpen($resource));

        if ($resources === []) {
            return [];
        }

        $query = Product::query()
            ->with('category:id,name')
            ->whereIn('type', array_keys($resources))
            ->orderBy('name');

        if (ProductBarcodeSearch::enabled()) {
            ProductBarcodeSearch::whereMatches($query, $term);
        } else {
            $this->whereLike($query, ['name'], $term);
        }

        return $this->hits(
            $query,
            fn (Product $product): ?string => $this->urlFor($resources[$product->type?->value ?? ''] ?? null, $product),
            fn (Product $product): string => (string) $product->name,
            fn (Product $product): array => array_filter([
                'النوع' => $product->type?->getLabel(),
                'الفئة' => $product->category?->name,
                'السعر' => $product->price !== null ? number_format((float) $product->price, 2) : null,
                'الباركود' => ProductBarcodeSearch::enabled() ? $product->barcode : null,
            ], fn (mixed $value): bool => filled($value)),
        );
    }

    /**
     * @return list<GlobalSearchResult>
     */
    private function orders(string $term): array
    {
        if (! $this->isOpen(OrderResource::class)) {
            return [];
        }

        $query = Order::query()
            ->with('customer:id,name')
            ->latest('id');
        $this->whereLike($query, ['order_number'], $term);

        return $this->hits(
            $query,
            fn (Order $order): ?string => $this->urlFor(OrderResource::class, $order),
            fn (Order $order): string => 'طلب رقم '.$order->order_number,
            fn (Order $order): array => array_filter([
                'النوع' => app(OrderTypeCatalog::class)->display((string) $order->type)->label,
                'الحالة' => $order->status?->getLabel(),
                'العميل' => $order->customer?->name,
                'الإجمالي' => number_format((float) $order->total, 2),
            ], fn (mixed $value): bool => filled($value)),
        );
    }

    /**
     * @return list<GlobalSearchResult>
     */
    private function customers(string $term): array
    {
        if (! $this->isOpen(CustomerResource::class)) {
            return [];
        }

        $query = Customer::query()->orderBy('name');
        $this->whereLike($query, ['name', 'phone'], $term);

        return $this->hits(
            $query,
            fn (Customer $customer): ?string => $this->urlFor(CustomerResource::class, $customer),
            fn (Customer $customer): string => (string) $customer->name,
            fn (Customer $customer): array => array_filter(['الهاتف' => $customer->phone], fn (mixed $value): bool => filled($value)),
        );
    }

    /**
     * @return list<GlobalSearchResult>
     */
    private function suppliers(string $term): array
    {
        if (! $this->isOpen(SupplierResource::class)) {
            return [];
        }

        $query = Supplier::query()->orderBy('name');
        $this->whereLike($query, ['name', 'phone'], $term);

        return $this->hits(
            $query,
            fn (Supplier $supplier): ?string => $this->urlFor(SupplierResource::class, $supplier),
            fn (Supplier $supplier): string => (string) $supplier->name,
            fn (Supplier $supplier): array => array_filter(['الهاتف' => $supplier->phone], fn (mixed $value): bool => filled($value)),
        );
    }

    /**
     * @return list<GlobalSearchResult>
     */
    private function purchaseInvoices(string $term): array
    {
        if (! $this->isOpen(PurchaseInvoiceResource::class)) {
            return [];
        }

        $number = ltrim($term, '#');
        $query = PurchaseInvoice::query()
            ->with('supplier:id,name')
            ->latest('id');

        if (ctype_digit($number)) {
            $query->where('id', (int) $number);
        } else {
            // Only a number identifies an invoice; a name matches its supplier.
            $query->whereHas('supplier', fn (Builder $supplier) => $this->whereLike($supplier, ['name'], $term));
        }

        return $this->hits(
            $query,
            fn (PurchaseInvoice $invoice): ?string => $this->urlFor(PurchaseInvoiceResource::class, $invoice),
            fn (PurchaseInvoice $invoice): string => 'فاتورة شراء رقم '.$invoice->id,
            fn (PurchaseInvoice $invoice): array => array_filter([
                'المورد' => $invoice->supplier?->name,
                'التاريخ' => $invoice->business_date?->format('Y-m-d'),
                'الإجمالي' => number_format((float) $invoice->total, 2),
            ], fn (mixed $value): bool => filled($value)),
        );
    }

    /**
     * @return list<GlobalSearchResult>
     */
    private function categories(string $term): array
    {
        if (! $this->isOpen(CategoryResource::class)) {
            return [];
        }

        $query = Category::query()->with('parent:id,name')->orderBy('name');
        $this->whereLike($query, ['name'], $term);

        return $this->hits(
            $query,
            fn (Category $category): ?string => $this->urlFor(CategoryResource::class, $category),
            fn (Category $category): string => (string) $category->name,
            fn (Category $category): array => array_filter(['التابعة لـ' => $category->parent?->name], fn (mixed $value): bool => filled($value)),
        );
    }

    /**
     * @return list<GlobalSearchResult>
     */
    private function users(string $term): array
    {
        if (! $this->isOpen(UserResource::class)) {
            return [];
        }

        // Same filter as the users screen: the vendor account never shows up.
        $query = User::query()->where('users.is_vendor', false)->orderBy('name');
        $this->whereLike($query, ['name', 'email'], $term);

        return $this->hits(
            $query,
            fn (User $user): ?string => $this->urlFor(UserResource::class, $user),
            fn (User $user): string => (string) $user->name,
            fn (User $user): array => array_filter(['البريد' => $user->email], fn (mixed $value): bool => filled($value)),
        );
    }

    /**
     * Run the query with a small over-fetch (hits the user may not open are
     * dropped) and turn what is left into results.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  callable(TModel): ?string  $url
     * @param  callable(TModel): string  $title
     * @param  callable(TModel): array<string, string>  $details
     * @return list<GlobalSearchResult>
     */
    private function hits(Builder $query, callable $url, callable $title, callable $details): array
    {
        /** @var Collection<int, TModel> $records */
        $records = $query->limit(self::LIMIT * 3)->get();

        $hits = [];
        foreach ($records as $record) {
            $target = $url($record);

            if ($target === null) {
                continue;
            }

            $hits[] = new GlobalSearchResult($title($record), $target, $details($record));

            if (count($hits) >= self::LIMIT) {
                break;
            }
        }

        return $hits;
    }

    /**
     * Whether the resource is open to the signed-in user at all: its policy
     * and the module and feature switches that hide its screens.
     *
     * @param  class-string<resource>  $resource
     */
    private function isOpen(string $resource): bool
    {
        return ModuleScreens::allows($resource) && $resource::canAccess();
    }

    /**
     * A link to the record's view page, or its edit page when there is no view
     * page or the user may only edit. Null when the user can open neither.
     *
     * @param  class-string<resource>|null  $resource
     */
    private function urlFor(?string $resource, Model $record): ?string
    {
        if ($resource === null) {
            return null;
        }

        foreach (['view' => 'canView', 'edit' => 'canEdit'] as $page => $can) {
            if ($resource::hasPage($page) && $resource::$can($record)) {
                return $resource::getUrl($page, ['record' => $record], panel: Filament::getCurrentOrDefaultPanel()?->getId());
            }
        }

        return null;
    }

    /**
     * @param  Builder<*>  $query
     * @param  list<string>  $columns
     */
    private function whereLike(Builder $query, array $columns, string $term): void
    {
        $like = "%{$term}%";

        $query->where(function (Builder $group) use ($columns, $like): void {
            foreach ($columns as $column) {
                $group->orWhere($column, 'like', $like);
            }
        });
    }
}
