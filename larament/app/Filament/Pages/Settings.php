<?php

namespace App\Filament\Pages;

use App\Core\Contracts\WebsiteLink;
use App\Costing\CostingMethod;
use App\Costing\CostingMethodSwitcher;
use App\Enums\KdsSound;
use App\Enums\OrderNumberMode;
use App\Enums\ProductType;
use App\Enums\SettingKey;
use App\Models\OrderTypeRow;
use App\Models\Product;
use App\Modules\Module;
use App\Modules\Wording;
use App\Orders\CashierTabLayout;
use App\Orders\OrderTypeCatalog;
use App\Services\FeatureService;
use App\Services\PrintService;
use App\Services\Products\RecipeCycleDetectionService;
use App\Services\SettingsService;
use App\Support\AdminUi;
use Closure;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @property Schema $form
 */
class Settings extends Page implements HasForms
{
    use InteractsWithForms;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('manage_settings') ?? false;
    }

    /**
     * Service charge and the KDS tab belong to the Restaurant module.
     */
    private static function restaurantEnabled(): bool
    {
        return app(FeatureService::class)->moduleEnabled(Module::RESTAURANT);
    }

    /**
     * The tabs a link can open with `?tab=`, by stable name. In the new admin UI
     * each tab answers to its name; the old UI keeps the keys Filament derives
     * from the labels, so its page is exactly what it was.
     */
    public const TAB_GENERAL = 'general';

    public const TAB_RESTAURANT = 'restaurant';

    public const TAB_BRANCHES = 'branches';

    public const TAB_SHIFTS = 'shifts';

    public const TAB_CASHIER = 'cashier';

    public const TAB_PURCHASES = 'purchases';

    public const TAB_KDS = 'kds';

    public const TAB_DIAGNOSTICS = 'diagnostics';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected string $view = 'filament.pages.settings';

    protected static ?string $navigationLabel = 'الإعدادات';

    protected static ?string $title = 'إعدادات النظام';

    protected static string|\UnitEnum|null $navigationGroup = 'إدارة النظام';

    protected static ?int $navigationSort = 100;

    public ?array $data = [];

    public ?array $cycleDiagnosisResult = null;

    /**
     * Filament's own tab key (the label's slug) in the old UI, the stable name in the new one.
     */
    private static function tabKey(string $name): Closure
    {
        return function (Tabs\Tab $component) use ($name): string {
            if (AdminUi::usesNewUi()) {
                return $name;
            }

            $label = $component->getLabel();
            $statePath = $component->getStatePath();

            return Str::slug(Str::transliterate($label, strict: true)).'::'.(filled($statePath) ? "{$statePath}::tab" : 'tab');
        };
    }

    /**
     * A small header link from a related screen to one Settings tab. New admin
     * UI only, and only for a user who can open Settings.
     */
    public static function tabLink(string $tab, string $label): Action
    {
        return Action::make('settings-'.$tab)
            ->label($label)
            ->icon('heroicon-o-cog-6-tooth')
            ->color('gray')
            ->url(fn (): string => static::getUrl(['tab' => $tab]))
            ->visible(fn (): bool => AdminUi::usesNewUi() && static::canAccess());
    }

    public function mount(): void
    {
        $settingsService = app(SettingsService::class);
        $settings = $settingsService->all();
        $defaults = $settingsService->getDefaults();

        // Business type, modules and feature flags belong to the vendor
        // console; this page never shows, saves or resets them.
        $defaults = array_filter(
            $defaults,
            fn (string $key): bool => ! (SettingKey::tryFrom($key)?->isVendorOwned() ?? false),
            ARRAY_FILTER_USE_KEY,
        );

        // Initialize data with defaults first
        $this->data = $defaults;
        foreach ($this->data as $key => $value) {
            if (SettingKey::tryFrom($key)?->isBooleanSetting()) {
                $this->data[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            }
        }

        // Override with existing settings, ensuring they are strings or booleans
        foreach ($settings as $key => $value) {
            if (in_array($key, array_keys($defaults))) {
                if (SettingKey::tryFrom($key)?->isBooleanSetting()) {
                    $this->data[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                } else {
                    $this->data[$key] = is_array($value) ? json_encode($value) : (string) $value;
                }
            }
        }

        // Decode the stored kds_order_type_targets JSON object into one
        // numeric state per order type so each input gets its own value.
        $targets = [];
        $storedTargets = $this->data[SettingKey::KDS_ORDER_TYPE_TARGETS->value] ?? '{}';
        if (is_string($storedTargets)) {
            $targets = json_decode($storedTargets, true) ?: [];
        }

        $this->data[SettingKey::KDS_ORDER_TYPE_TARGETS->value] = [];
        foreach (app(OrderTypeCatalog::class)->active() as $type) {
            $minutes = $targets[$type->code] ?? null;
            $this->data[SettingKey::KDS_ORDER_TYPE_TARGETS->value][$type->code] = ($minutes === null || $minutes === '')
                ? ''
                : (string) $minutes;
        }

        $this->data[SettingKey::CASHIER_TABS->value] = app(CashierTabLayout::class)->entriesForEditor();

        $this->form->fill($this->data);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('settings')
                    ->persistTabInQueryString()
                    ->tabs([
                        Tabs\Tab::make('الإعدادات العامة')
                            ->key(self::tabKey(self::TAB_GENERAL), isInheritable: false)
                            ->icon('heroicon-m-cog-6-tooth')
                            ->badge(fn (Tabs\Tab $component): ?int => $this->tabErrorCount($component))
                            ->badgeColor('danger')
                            ->schema([
                                Section::make()
                                    ->description('إعدادات النظام الأساسية')
                                    ->schema([
                                        Grid::make(2)
                                            ->schema([
                                                TextInput::make(SettingKey::WEBSITE_URL->value)
                                                    ->label(SettingKey::WEBSITE_URL->label())
                                                    ->helperText(SettingKey::WEBSITE_URL->helperText())
                                                    ->url()
                                                    ->required()
                                                    ->placeholder(SettingKey::WEBSITE_URL->placeholder())
                                                    ->suffixAction(
                                                        Action::make('testWebsiteConnection')
                                                            ->label('اختبار الاتصال')
                                                            ->tooltip('اختبار رابط الموقع ورمز الربط دون حفظ')
                                                            ->icon('heroicon-m-signal')
                                                            ->action(fn () => $this->testWebsiteConnection()),
                                                    ),

                                                TextInput::make(SettingKey::CASHIER_PRINTER_IP->value)
                                                    ->label(SettingKey::CASHIER_PRINTER_IP->label())
                                                    ->helperText(SettingKey::CASHIER_PRINTER_IP->helperText())
                                                    ->required()
                                                    ->placeholder(SettingKey::CASHIER_PRINTER_IP->placeholder()),

                                                TextInput::make(SettingKey::DINE_IN_SERVICE_CHARGE->value)
                                                    ->label(SettingKey::DINE_IN_SERVICE_CHARGE->label())
                                                    ->helperText(SettingKey::DINE_IN_SERVICE_CHARGE->helperText())
                                                    ->numeric()
                                                    ->step(0.01)
                                                    ->minValue(0)
                                                    ->maxValue(1)
                                                    ->required()
                                                    ->visible(self::restaurantEnabled())
                                                    ->placeholder(SettingKey::DINE_IN_SERVICE_CHARGE->placeholder()),

                                                TextInput::make(SettingKey::SCALE_BARCODE_PREFIX->value)
                                                    ->label(SettingKey::SCALE_BARCODE_PREFIX->label())
                                                    ->helperText(SettingKey::SCALE_BARCODE_PREFIX->helperText())
                                                    ->required()
                                                    ->maxLength(4)
                                                    ->placeholder(SettingKey::SCALE_BARCODE_PREFIX->placeholder()),

                                                TextInput::make(SettingKey::RETURNS_MAX_DAYS->value)
                                                    ->label(SettingKey::RETURNS_MAX_DAYS->label())
                                                    ->helperText(SettingKey::RETURNS_MAX_DAYS->helperText())
                                                    ->numeric()
                                                    ->required()
                                                    ->rules(SettingKey::RETURNS_MAX_DAYS->validationRules())
                                                    ->visible(fn (): bool => app(FeatureService::class)->returnsEnabled())
                                                    ->placeholder(SettingKey::RETURNS_MAX_DAYS->placeholder()),
                                            ]),

                                        Textarea::make(SettingKey::RECEIPT_FOOTER->value)
                                            ->label(SettingKey::RECEIPT_FOOTER->label())
                                            ->helperText(SettingKey::RECEIPT_FOOTER->helperText())
                                            ->placeholder(SettingKey::RECEIPT_FOOTER->placeholder())
                                            ->rows(3)
                                            ->maxLength(500),

                                        Toggle::make(SettingKey::SHOW_PAYMENT_METHODS_ON_RECEIPT->value)
                                            ->label(SettingKey::SHOW_PAYMENT_METHODS_ON_RECEIPT->label())
                                            ->helperText(SettingKey::SHOW_PAYMENT_METHODS_ON_RECEIPT->helperText())
                                            ->inline(false),

                                        Toggle::make(SettingKey::RECEIPT_SHOW_ORDER_WORD->value)
                                            ->label(SettingKey::RECEIPT_SHOW_ORDER_WORD->label())
                                            ->helperText(SettingKey::RECEIPT_SHOW_ORDER_WORD->helperText())
                                            ->inline(false),
                                    ]),

                                // Shown only while the vendor has switched purchase barcodes on.
                                Section::make('باركود فواتير الشراء')
                                    ->description('المسلسل الذي يستخدمه زر «توليد باركود للأصناف» في فاتورة الشراء.')
                                    ->visible(fn (): bool => app(FeatureService::class)->purchaseBarcodesEnabled())
                                    ->schema([
                                        Grid::make(3)
                                            ->schema([
                                                TextInput::make(SettingKey::PURCHASE_BARCODE_PREFIX->value)
                                                    ->label(SettingKey::PURCHASE_BARCODE_PREFIX->label())
                                                    ->helperText(SettingKey::PURCHASE_BARCODE_PREFIX->helperText())
                                                    ->placeholder(SettingKey::PURCHASE_BARCODE_PREFIX->placeholder())
                                                    ->rules(SettingKey::PURCHASE_BARCODE_PREFIX->validationRules())
                                                    ->maxLength(10)
                                                    ->live(onBlur: true),

                                                TextInput::make(SettingKey::PURCHASE_BARCODE_DIGITS->value)
                                                    ->label(SettingKey::PURCHASE_BARCODE_DIGITS->label())
                                                    ->helperText(SettingKey::PURCHASE_BARCODE_DIGITS->helperText())
                                                    ->placeholder(SettingKey::PURCHASE_BARCODE_DIGITS->placeholder())
                                                    ->numeric()
                                                    ->integer()
                                                    ->minValue(1)
                                                    ->maxValue(12)
                                                    ->required()
                                                    ->live(onBlur: true),

                                                TextInput::make(SettingKey::PURCHASE_BARCODE_NEXT_NUMBER->value)
                                                    ->label(SettingKey::PURCHASE_BARCODE_NEXT_NUMBER->label())
                                                    ->helperText(fn (Get $get): string => SettingKey::PURCHASE_BARCODE_NEXT_NUMBER->helperText()
                                                        .' أول باركود: '.self::purchaseBarcodeExample($get))
                                                    ->placeholder(SettingKey::PURCHASE_BARCODE_NEXT_NUMBER->placeholder())
                                                    ->numeric()
                                                    ->integer()
                                                    ->minValue(0)
                                                    ->required()
                                                    ->live(onBlur: true),
                                            ]),
                                    ]),

                                Section::make('ترقيم الطلبات')
                                    ->description('الرقم الذي يظهر على الإيصال وفي شاشة الكاشير والتقارير.')
                                    ->schema([
                                        Radio::make(SettingKey::ORDER_NUMBER_MODE->value)
                                            ->label(SettingKey::ORDER_NUMBER_MODE->label())
                                            ->helperText(SettingKey::ORDER_NUMBER_MODE->helperText())
                                            ->options(OrderNumberMode::options())
                                            ->default(OrderNumberMode::SEQUENTIAL->value)
                                            ->rules(SettingKey::ORDER_NUMBER_MODE->validationRules())
                                            ->live()
                                            ->required(),

                                        TextInput::make(SettingKey::ORDER_NUMBER_RANDOM_DIGITS->value)
                                            ->label(SettingKey::ORDER_NUMBER_RANDOM_DIGITS->label())
                                            ->helperText(SettingKey::ORDER_NUMBER_RANDOM_DIGITS->helperText())
                                            ->placeholder(SettingKey::ORDER_NUMBER_RANDOM_DIGITS->placeholder())
                                            ->numeric()
                                            ->integer()
                                            ->minValue(SettingKey::ORDER_NUMBER_RANDOM_MIN_DIGITS)
                                            ->maxValue(SettingKey::ORDER_NUMBER_RANDOM_MAX_DIGITS)
                                            ->rules(SettingKey::ORDER_NUMBER_RANDOM_DIGITS->validationRules())
                                            ->visible(fn (Get $get): bool => $get(SettingKey::ORDER_NUMBER_MODE->value) === OrderNumberMode::RANDOM->value)
                                            ->required(),
                                    ]),

                                Section::make('بادج الدخول')
                                    ->description('كارت الباركود الذي يدخل به الكاشير إلى نقطة البيع.')
                                    ->schema([
                                        TextInput::make(SettingKey::BADGE_CODE_LENGTH->value)
                                            ->label(SettingKey::BADGE_CODE_LENGTH->label())
                                            ->helperText(SettingKey::BADGE_CODE_LENGTH->helperText())
                                            ->placeholder(SettingKey::BADGE_CODE_LENGTH->placeholder())
                                            ->numeric()
                                            ->integer()
                                            ->minValue(SettingKey::BADGE_CODE_MIN_LENGTH)
                                            ->maxValue(SettingKey::BADGE_CODE_MAX_LENGTH)
                                            ->rules(SettingKey::BADGE_CODE_LENGTH->validationRules())
                                            ->required(),
                                        TextInput::make(SettingKey::CAPTAIN_IDLE_MINUTES->value)
                                            ->label(SettingKey::CAPTAIN_IDLE_MINUTES->label())
                                            ->helperText(SettingKey::CAPTAIN_IDLE_MINUTES->helperText())
                                            ->placeholder(SettingKey::CAPTAIN_IDLE_MINUTES->placeholder())
                                            ->numeric()
                                            ->integer()
                                            ->minValue(SettingKey::CAPTAIN_IDLE_MIN_MINUTES)
                                            ->maxValue(SettingKey::CAPTAIN_IDLE_MAX_MINUTES)
                                            ->rules(SettingKey::CAPTAIN_IDLE_MINUTES->validationRules())
                                            ->visible(fn (): bool => app(FeatureService::class)->captainModeEnabled())
                                            ->required(),
                                    ]),
                            ]),

                        Tabs\Tab::make(Wording::text('إعدادات المطعم'))
                            ->key(self::tabKey(self::TAB_RESTAURANT), isInheritable: false)
                            ->icon('heroicon-m-building-storefront')
                            ->badge(fn (Tabs\Tab $component): ?int => $this->tabErrorCount($component))
                            ->badgeColor('danger')
                            ->schema([
                                Section::make()
                                    ->description(Wording::text('معلومات المطعم الأساسية'))
                                    ->schema([
                                        TextInput::make(SettingKey::RESTAURANT_NAME->value)
                                            ->label(SettingKey::RESTAURANT_NAME->label())
                                            ->helperText(SettingKey::RESTAURANT_NAME->helperText())
                                            ->required()
                                            ->placeholder(SettingKey::RESTAURANT_NAME->placeholder())
                                            ->maxLength(255),

                                        Grid::make(2)
                                            ->schema([
                                                FileUpload::make(SettingKey::RESTAURANT_PRINT_LOGO->value)
                                                    ->label(SettingKey::RESTAURANT_PRINT_LOGO->label())
                                                    ->helperText(SettingKey::RESTAURANT_PRINT_LOGO->helperText())
                                                    ->image()
                                                    ->imageEditor()
                                                    ->directory('logos')
                                                    ->visibility('public')
                                                    ->moveFiles()
                                                    ->acceptedFileTypes(['image/png'])
                                                    ->maxSize(2048) // 2MB limit
                                                    ->afterStateUpdated(function ($state) {
                                                        if ($state && is_string($state)) {
                                                            // Copy to public/images/logo.png
                                                            $sourcePath = Storage::disk('public')->path($state);
                                                            $destPath = public_path('images/logo.png');

                                                            if (file_exists($sourcePath)) {
                                                                @mkdir(dirname($destPath), 0755, true);
                                                                copy($sourcePath, $destPath);
                                                            }
                                                        }
                                                    }),

                                                FileUpload::make(SettingKey::RESTAURANT_OFFICIAL_LOGO->value)
                                                    ->label(SettingKey::RESTAURANT_OFFICIAL_LOGO->label())
                                                    ->helperText(SettingKey::RESTAURANT_OFFICIAL_LOGO->helperText())
                                                    ->image()
                                                    ->imageEditor()
                                                    ->directory('logos')
                                                    ->visibility('public')
                                                    ->moveFiles()
                                                    ->acceptedFileTypes(['image/jpeg', 'image/jpg'])
                                                    ->maxSize(2048) // 2MB limit
                                                    ->afterStateUpdated(function ($state) {
                                                        if ($state && is_string($state)) {
                                                            // Copy to public/images/logo.jpg
                                                            $sourcePath = Storage::disk('public')->path($state);
                                                            $destPath = public_path('images/logo.jpg');

                                                            if (file_exists($sourcePath)) {
                                                                @mkdir(dirname($destPath), 0755, true);
                                                                copy($sourcePath, $destPath);
                                                            }
                                                        }
                                                    }),

                                                FileUpload::make(SettingKey::RESTAURANT_QR_LOGO->value)
                                                    ->label(SettingKey::RESTAURANT_QR_LOGO->label())
                                                    ->helperText(SettingKey::RESTAURANT_QR_LOGO->helperText())
                                                    ->image()
                                                    ->imageEditor()
                                                    ->directory('logos')
                                                    ->visibility('public')
                                                    ->moveFiles()
                                                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/jpg'])
                                                    ->maxSize(2048) // 2MB limit
                                                    ->columnSpanFull(),
                                            ]),
                                    ]),
                            ]),

                        Tabs\Tab::make('إدارة الفروع')
                            ->key(self::tabKey(self::TAB_BRANCHES), isInheritable: false)
                            ->icon('heroicon-m-building-office')
                            ->badge(fn (Tabs\Tab $component): ?int => $this->tabErrorCount($component))
                            ->badgeColor('danger')
                            ->schema([
                                Section::make()
                                    ->description('إعدادات شبكة الفروع والاتصال')
                                    ->schema([
                                        Grid::make(2)
                                            ->schema([
                                                Select::make(SettingKey::NODE_TYPE->value)
                                                    ->label(SettingKey::NODE_TYPE->label())
                                                    ->helperText(SettingKey::NODE_TYPE->helperText())
                                                    ->options([
                                                        'master' => 'رئيسية',
                                                        'slave' => 'فرع',
                                                        'independent' => 'مستقلة',
                                                    ])
                                                    ->required()
                                                    ->live(),

                                                TextInput::make(SettingKey::MASTER_NODE_LINK->value)
                                                    ->label(SettingKey::MASTER_NODE_LINK->label())
                                                    ->helperText(SettingKey::MASTER_NODE_LINK->helperText())
                                                    ->url()
                                                    ->placeholder(SettingKey::MASTER_NODE_LINK->placeholder())
                                                    ->visible(fn (Get $get): bool => $get(SettingKey::NODE_TYPE->value) === 'slave')
                                                    ->required(fn (Get $get): bool => $get(SettingKey::NODE_TYPE->value) === 'slave'),
                                            ]),
                                    ]),

                                Section::make('مفتاح الربط (API)')
                                    ->description('المفتاح يستخدمه الموقع الإلكتروني والفروع للاتصال بهذه النقطة، ويجب أن يكون نفسه هنا وفي الموقع وفي كل فرع. رمز التكامل تستخدمه هذه النقطة لإرسال حالات الطلبات إلى الموقع.')
                                    ->schema([
                                        TextInput::make(SettingKey::WEB_API_KEY->value)
                                            ->label(SettingKey::WEB_API_KEY->label())
                                            ->helperText(fn (?string $state): string => ($state === null || $state === '') && $this->envWebApiKeyIsSet()
                                                ? 'لا يوجد مفتاح محفوظ هنا، ويتم حالياً استخدام WEB_API_KEY من ملف .env.'
                                                : SettingKey::WEB_API_KEY->helperText())
                                            ->placeholder(SettingKey::WEB_API_KEY->placeholder())
                                            ->password()
                                            ->revealable()
                                            ->copyable(copyMessage: 'تم نسخ المفتاح')
                                            ->rules(SettingKey::WEB_API_KEY->validationRules())
                                            ->suffixAction(
                                                Action::make('generateWebApiKey')
                                                    ->label('توليد مفتاح')
                                                    ->tooltip('توليد مفتاح جديد وحفظه')
                                                    ->icon('heroicon-m-key')
                                                    ->requiresConfirmation()
                                                    ->modalHeading('توليد مفتاح API جديد')
                                                    ->modalDescription('سيتم حفظ مفتاح جديد فوراً. أي موقع أو فرع يستخدم المفتاح القديم سيتوقف عن الاتصال حتى تضع المفتاح الجديد في إعداداته.')
                                                    ->modalSubmitActionLabel('توليد وحفظ')
                                                    ->action(fn () => $this->generateWebApiKey()),
                                            ),

                                        TextInput::make(SettingKey::WEBSITE_INTEGRATION_TOKEN->value)
                                            ->label(SettingKey::WEBSITE_INTEGRATION_TOKEN->label())
                                            ->helperText(SettingKey::WEBSITE_INTEGRATION_TOKEN->helperText())
                                            ->placeholder(SettingKey::WEBSITE_INTEGRATION_TOKEN->placeholder())
                                            ->password()
                                            ->revealable()
                                            ->copyable(copyMessage: 'تم نسخ الرمز')
                                            ->rules(SettingKey::WEBSITE_INTEGRATION_TOKEN->validationRules()),
                                    ]),
                            ]),

                        Tabs\Tab::make('إدارة الورديات')
                            ->key(self::tabKey(self::TAB_SHIFTS), isInheritable: false)
                            ->icon('heroicon-m-clock')
                            ->badge(fn (Tabs\Tab $component): ?int => $this->tabErrorCount($component))
                            ->badgeColor('danger')
                            ->schema([
                                Section::make()
                                    ->description('إعدادات خاصة بإدارة الورديات والطلبات')
                                    ->schema([
                                        Toggle::make(SettingKey::ALLOW_WEB_ORDERS_SHIFT_TRANSFER->value)
                                            ->label(SettingKey::ALLOW_WEB_ORDERS_SHIFT_TRANSFER->label())
                                            ->helperText(SettingKey::ALLOW_WEB_ORDERS_SHIFT_TRANSFER->helperText())
                                            ->inline(false),
                                    ]),
                            ]),

                        Tabs\Tab::make('تبويبات الكاشير')
                            ->key(self::tabKey(self::TAB_CASHIER), isInheritable: false)
                            ->icon('heroicon-m-view-columns')
                            ->badge(fn (Tabs\Tab $component): ?int => $this->tabErrorCount($component))
                            ->badgeColor('danger')
                            ->schema([
                                Section::make('طريقة العرض')
                                    ->schema([
                                        Radio::make(SettingKey::CASHIER_TABS_ORIENTATION->value)
                                            ->label(SettingKey::CASHIER_TABS_ORIENTATION->label())
                                            ->helperText(SettingKey::CASHIER_TABS_ORIENTATION->helperText())
                                            ->options([
                                                'horizontal' => 'أفقي (أعلى الشاشة)',
                                                'vertical' => 'عمودي (جانب الشاشة)',
                                            ])
                                            ->inline()
                                            ->default('horizontal')
                                            ->required(),
                                    ]),

                                Section::make('ترتيب وظهور التبويبات')
                                    ->description(SettingKey::CASHIER_TABS->helperText())
                                    ->schema([
                                        Repeater::make(SettingKey::CASHIER_TABS->value)
                                            ->hiddenLabel()
                                            ->table([
                                                TableColumn::make('التبويب'),
                                                TableColumn::make('مرئي')
                                                    ->width('120px')
                                                    ->alignment(Alignment::Center),
                                            ])
                                            ->schema([
                                                Hidden::make('key'),

                                                TextInput::make('label')
                                                    ->label('التبويب')
                                                    ->hiddenLabel()
                                                    ->disabled()
                                                    ->dehydrated(false),

                                                Toggle::make('visible')
                                                    ->label('مرئي')
                                                    ->hiddenLabel(),
                                            ])
                                            ->addable(false)
                                            ->deletable(false)
                                            ->reorderable()
                                            ->columnSpanFull(),
                                    ]),
                            ]),

                        Tabs\Tab::make('إدارة المشتريات')
                            ->key(self::tabKey(self::TAB_PURCHASES), isInheritable: false)
                            ->icon('heroicon-m-shopping-cart')
                            ->badge(fn (Tabs\Tab $component): ?int => $this->tabErrorCount($component))
                            ->badgeColor('danger')
                            ->schema([
                                Section::make()
                                    ->description('إعدادات خاصة بفواتير الشراء وتكاليف المنتجات')
                                    ->schema([
                                        Select::make(SettingKey::COSTING_METHOD->value)
                                            ->label(SettingKey::COSTING_METHOD->label())
                                            ->helperText(SettingKey::COSTING_METHOD->helperText())
                                            ->options(CostingMethod::options())
                                            ->required(),
                                    ]),
                            ]),

                        Tabs\Tab::make('شاشة المطبخ (KDS)')
                            ->key(self::tabKey(self::TAB_KDS), isInheritable: false)
                            ->visible(self::restaurantEnabled())
                            ->icon('heroicon-m-tv')
                            ->badge(fn (Tabs\Tab $component): ?int => $this->tabErrorCount($component))
                            ->badgeColor('danger')
                            ->schema([
                                Section::make()
                                    ->description('إعدادات نظام عرض المطبخ')
                                    ->schema([
                                        Grid::make(3)
                                            ->schema([
                                                Toggle::make(SettingKey::KDS_ITEM_TRACKING->value)
                                                    ->label(SettingKey::KDS_ITEM_TRACKING->label())
                                                    ->helperText(SettingKey::KDS_ITEM_TRACKING->helperText())
                                                    ->inline(false),

                                                Toggle::make(SettingKey::KDS_AUTO_FINISH_ON_COMPLETE->value)
                                                    ->label(SettingKey::KDS_AUTO_FINISH_ON_COMPLETE->label())
                                                    ->helperText(SettingKey::KDS_AUTO_FINISH_ON_COMPLETE->helperText())
                                                    ->inline(false),

                                                Toggle::make(SettingKey::KDS_CASHIER_STATUS_ENABLED->value)
                                                    ->label(SettingKey::KDS_CASHIER_STATUS_ENABLED->label())
                                                    ->helperText(SettingKey::KDS_CASHIER_STATUS_ENABLED->helperText())
                                                    ->inline(false),
                                            ]),

                                        Grid::make(2)
                                            ->schema([
                                                TextInput::make(SettingKey::KDS_DEFAULT_PREP_MINUTES->value)
                                                    ->label(SettingKey::KDS_DEFAULT_PREP_MINUTES->label())
                                                    ->helperText(SettingKey::KDS_DEFAULT_PREP_MINUTES->helperText())
                                                    ->numeric()
                                                    ->rules(SettingKey::KDS_DEFAULT_PREP_MINUTES->validationRules())
                                                    ->placeholder(SettingKey::KDS_DEFAULT_PREP_MINUTES->placeholder()),

                                                TextInput::make(SettingKey::KDS_WARNING_PERCENT->value)
                                                    ->label(SettingKey::KDS_WARNING_PERCENT->label())
                                                    ->helperText(SettingKey::KDS_WARNING_PERCENT->helperText())
                                                    ->numeric()
                                                    ->suffix('%')
                                                    ->rules(SettingKey::KDS_WARNING_PERCENT->validationRules())
                                                    ->placeholder(SettingKey::KDS_WARNING_PERCENT->placeholder()),

                                                TextInput::make(SettingKey::KDS_RECALL_MINUTES->value)
                                                    ->label(SettingKey::KDS_RECALL_MINUTES->label())
                                                    ->helperText(SettingKey::KDS_RECALL_MINUTES->helperText())
                                                    ->numeric()
                                                    ->rules(SettingKey::KDS_RECALL_MINUTES->validationRules())
                                                    ->placeholder(SettingKey::KDS_RECALL_MINUTES->placeholder()),

                                                TextInput::make(SettingKey::KDS_SOUND_VOLUME->value)
                                                    ->label(SettingKey::KDS_SOUND_VOLUME->label())
                                                    ->helperText(SettingKey::KDS_SOUND_VOLUME->helperText())
                                                    ->numeric()
                                                    ->rules(SettingKey::KDS_SOUND_VOLUME->validationRules())
                                                    ->placeholder(SettingKey::KDS_SOUND_VOLUME->placeholder()),

                                                TextInput::make(SettingKey::KDS_REMINDER_SECONDS->value)
                                                    ->label(SettingKey::KDS_REMINDER_SECONDS->label())
                                                    ->helperText(SettingKey::KDS_REMINDER_SECONDS->helperText())
                                                    ->numeric()
                                                    ->rules(SettingKey::KDS_REMINDER_SECONDS->validationRules())
                                                    ->placeholder(SettingKey::KDS_REMINDER_SECONDS->placeholder()),
                                            ]),

                                        Grid::make(2)
                                            ->schema([
                                                Select::make(SettingKey::KDS_NEW_ORDER_SOUND->value)
                                                    ->label(SettingKey::KDS_NEW_ORDER_SOUND->label())
                                                    ->helperText(SettingKey::KDS_NEW_ORDER_SOUND->helperText())
                                                    ->options($this->kdsSoundOptions())
                                                    ->rules(SettingKey::KDS_NEW_ORDER_SOUND->validationRules())
                                                    ->placeholder(SettingKey::KDS_NEW_ORDER_SOUND->placeholder()),

                                                Select::make(SettingKey::KDS_CHANGE_SOUND->value)
                                                    ->label(SettingKey::KDS_CHANGE_SOUND->label())
                                                    ->helperText(SettingKey::KDS_CHANGE_SOUND->helperText())
                                                    ->options($this->kdsSoundOptions())
                                                    ->rules(SettingKey::KDS_CHANGE_SOUND->validationRules())
                                                    ->placeholder(SettingKey::KDS_CHANGE_SOUND->placeholder()),

                                                Select::make(SettingKey::KDS_CANCEL_SOUND->value)
                                                    ->label(SettingKey::KDS_CANCEL_SOUND->label())
                                                    ->helperText(SettingKey::KDS_CANCEL_SOUND->helperText())
                                                    ->options($this->kdsSoundOptions())
                                                    ->rules(SettingKey::KDS_CANCEL_SOUND->validationRules())
                                                    ->placeholder(SettingKey::KDS_CANCEL_SOUND->placeholder()),
                                            ]),

                                        Fieldset::make('الوقت المستهدف حسب نوع الطلب (اختياري)')
                                            ->columns(3)
                                            ->schema(app(OrderTypeCatalog::class)->active()
                                                ->map(fn (OrderTypeRow $type): TextInput => TextInput::make(SettingKey::KDS_ORDER_TYPE_TARGETS->value.'.'.$type->code)
                                                    ->label($type->label)
                                                    ->helperText('يُستخدم عندما لا يحدد الصنف أو التصنيف وقتاً')
                                                    ->numeric()
                                                    ->minValue(1)
                                                    ->maxValue(240)
                                                    ->placeholder('-')
                                                    ->nullable())
                                                ->all()),
                                    ]),
                            ]),

                        Tabs\Tab::make('التشخيص والصيانة')
                            ->key(self::tabKey(self::TAB_DIAGNOSTICS), isInheritable: false)
                            ->icon('heroicon-m-wrench-screwdriver')
                            ->badge(fn (Tabs\Tab $component): ?int => $this->tabErrorCount($component))
                            ->badgeColor('danger')
                            ->schema([
                                Section::make('تشخيص مكونات المنتجات المصنعة (Cyclic Dependencies)')
                                    ->description('فحص مكونات المنتجات المصنعة للتأكد من خلوها من التبعيات الدائرية والإشارات الذاتية التي تسبب استهلاك الذاكرة وتوقف النظام عند إتمام الطلبات.')
                                    ->schema([
                                        Actions::make([
                                            Action::make('checkCyclicDependencies')
                                                ->label('فحص التبعيات الدائرية')
                                                ->icon('heroicon-o-magnifying-glass')
                                                ->color('warning')
                                                ->action('runCycleDiagnosis'),

                                            Action::make('fixCyclicDependencies')
                                                ->label('إصلاح التبعيات الذاتية تلقائياً')
                                                ->icon('heroicon-o-wrench')
                                                ->color('danger')
                                                ->requiresConfirmation()
                                                ->modalHeading('تأكيد إصلاح التبعيات الدائرية')
                                                ->modalDescription('سيتم حذف المكونات التي تشير إلى المنتج نفسه مباشرة لمنع انهيار النظام عند إتمام الطلبات. هل أنت متأكد؟')
                                                ->modalSubmitActionLabel('نعم، قم بالإصلاح')
                                                ->visible(fn () => ! empty($this->cycleDiagnosisResult['cycles']))
                                                ->action('fixCyclicDependenciesAction'),
                                        ]),

                                        View::make('filament.pages.partials.cycle-diagnosis-results'),
                                    ]),
                            ]),
                    ])
                    ->columnSpanFull(),
            ])
            ->statePath('data');
    }

    /**
     * The code the purchase barcode settings on screen would produce first.
     */
    private static function purchaseBarcodeExample(Get $get): string
    {
        $prefix = trim((string) $get(SettingKey::PURCHASE_BARCODE_PREFIX->value));
        $digits = min(12, max(1, (int) $get(SettingKey::PURCHASE_BARCODE_DIGITS->value)));
        $next = max(0, (int) $get(SettingKey::PURCHASE_BARCODE_NEXT_NUMBER->value));

        return $prefix.str_pad((string) $next, $digits, '0', STR_PAD_LEFT);
    }

    private function tabErrorCount(Tabs\Tab $tab): ?int
    {
        $errors = $this->getErrorBag()->getMessages();
        $fields = $tab->getChildSchema()->getFlatFields(withHidden: true);
        $count = 0;

        foreach (array_keys($errors) as $errorPath) {
            foreach ($fields as $field) {
                $path = $field->getStatePath();
                if ($errorPath === $path || str_starts_with($errorPath, $path.'.')) {
                    $count++;
                    break;
                }
            }
        }

        return $count ?: null;
    }

    public function save(): void
    {
        try {
            $data = $this->form->getState();

            // Encode the optional per-order-type minutes back into a JSON
            // object string, dropping empty entries for order types
            // that were not given a target.
            $targets = [];
            // The KDS tab is not rendered without the Restaurant module;
            // keep the stored targets untouched then.
            $hasTargets = array_key_exists(SettingKey::KDS_ORDER_TYPE_TARGETS->value, $data);
            $targetsState = $data[SettingKey::KDS_ORDER_TYPE_TARGETS->value] ?? [];
            if (is_array($targetsState)) {
                foreach (app(OrderTypeCatalog::class)->active() as $type) {
                    $minutes = $targetsState[$type->code] ?? null;
                    if ($minutes === null || (is_string($minutes) && trim($minutes) === '')) {
                        continue;
                    }

                    $targets[$type->code] = (int) $minutes;
                }
            }
            unset($data[SettingKey::KDS_ORDER_TYPE_TARGETS->value]);

            $cashierTabs = $data[SettingKey::CASHIER_TABS->value] ?? [];
            unset($data[SettingKey::CASHIER_TABS->value]);
            $cashierTabs = is_array($cashierTabs) ? $cashierTabs : [];

            // Ensure all values are strings before saving
            $cleanData = [];
            foreach ($data as $key => $value) {
                $settingKey = SettingKey::tryFrom($key);
                if ($settingKey?->isVendorOwned()) {
                    continue;
                }

                if ($settingKey?->isBooleanSetting()) {
                    $cleanData[$key] = $value ? 'true' : 'false';
                } else {
                    $cleanData[$key] = is_array($value) ? json_encode($value) : (string) $value;
                }
            }

            if ($hasTargets) {
                $cleanData[SettingKey::KDS_ORDER_TYPE_TARGETS->value] = count($targets) > 0
                    ? json_encode($targets)
                    : '{}';
            }

            $this->verifyWebsiteLink($cleanData);

            DB::transaction(function () use ($cashierTabs, $cleanData) {
                try {
                    app(CashierTabLayout::class)->save($cashierTabs);
                } catch (ValidationException $e) {
                    throw ValidationException::withMessages([
                        'data.'.SettingKey::CASHIER_TABS->value => $e->validator->errors()->first(SettingKey::CASHIER_TABS->value),
                    ]);
                }

                app(CostingMethodSwitcher::class)->switchTo(CostingMethod::from($cleanData[SettingKey::COSTING_METHOD->value]));
                unset($cleanData[SettingKey::COSTING_METHOD->value]);
                app(SettingsService::class)->setMultiple($cleanData);
            });

            // A paused website sync resumes as soon as the settings are saved (ADR 0002).
            if (app()->bound(WebsiteLink::class)) {
                app(WebsiteLink::class)->settingsSaved();
            }

            Notification::make()
                ->title('تم حفظ الإعدادات بنجاح')
                ->body('تم حفظ جميع الإعدادات في قاعدة البيانات')
                ->icon('heroicon-o-check-circle')
                ->iconColor('success')
                ->send();

        } catch (ValidationException $e) {
            // Let Filament/Livewire show the validation errors
            throw $e;
        } catch (Exception $e) {
            logger()->error('Error saving settings: '.$e->getMessage());
            Notification::make()
                ->title('خطأ في حفظ الإعدادات')
                ->body('حدث خطأ أثناء محاولة حفظ الإعدادات. يرجى المحاولة مرة أخرى.')
                ->icon('heroicon-o-x-circle')
                ->iconColor('danger')
                ->send();
        }
    }

    /**
     * «اختبار الاتصال» on save: a changed website URL or integration token is
     * tested against the website first, and a failing one is not saved
     * (ADR 0002), so a typo in the URL never reaches the sync queue.
     *
     * @param  array<string, string>  $cleanData
     *
     * @throws ValidationException
     */
    private function verifyWebsiteLink(array $cleanData): void
    {
        $urlKey = SettingKey::WEBSITE_URL->value;
        $tokenKey = SettingKey::WEBSITE_INTEGRATION_TOKEN->value;

        if (! array_key_exists($urlKey, $cleanData) && ! array_key_exists($tokenKey, $cleanData)) {
            return;
        }

        $url = trim($cleanData[$urlKey] ?? (string) setting(SettingKey::WEBSITE_URL));
        $token = trim($cleanData[$tokenKey] ?? (string) setting(SettingKey::WEBSITE_INTEGRATION_TOKEN));

        $unchanged = $url === trim((string) setting(SettingKey::WEBSITE_URL))
            && $token === trim((string) setting(SettingKey::WEBSITE_INTEGRATION_TOKEN));

        if ($unchanged || $url === '' || ! app()->bound(WebsiteLink::class)) {
            return;
        }

        $error = app(WebsiteLink::class)->verify($url, $token);
        if ($error === null) {
            return;
        }

        $field = $error === WebsiteLink::BAD_TOKEN ? $tokenKey : $urlKey;

        throw ValidationException::withMessages(['data.'.$field => $error]);
    }

    /**
     * Run «اختبار الاتصال» from the settings page without saving.
     */
    public function testWebsiteConnection(): void
    {
        $url = trim((string) ($this->data[SettingKey::WEBSITE_URL->value] ?? ''));
        $token = trim((string) ($this->data[SettingKey::WEBSITE_INTEGRATION_TOKEN->value] ?? ''));

        $error = app()->bound(WebsiteLink::class)
            ? app(WebsiteLink::class)->verify($url, $token)
            : WebsiteLink::UNREACHABLE;

        if ($error === null) {
            Notification::make()->title('تم الاتصال بالموقع بنجاح')->success()->send();

            return;
        }

        Notification::make()->title($error)->danger()->send();
    }

    /**
     * Generate a new web API key, save it at once and show it in the form.
     */
    public function generateWebApiKey(): void
    {
        $key = SettingsService::generateWebApiKey();
        app(SettingsService::class)->set(SettingKey::WEB_API_KEY->value, $key);

        $this->data[SettingKey::WEB_API_KEY->value] = $key;

        Notification::make()
            ->title('تم توليد مفتاح API جديد وحفظه')
            ->body('انسخ المفتاح وضعه في إعدادات الموقع الإلكتروني وفي كل فرع.')
            ->success()
            ->send();
    }

    private function envWebApiKeyIsSet(): bool
    {
        $fromEnv = config('app.web_api_key');

        return is_string($fromEnv) && $fromEnv !== '';
    }

    public function resetToDefaults(): void
    {
        try {
            $settingsService = app(SettingsService::class);
            $defaults = $settingsService->getDefaults();

            DB::transaction(function () use ($defaults, $settingsService): void {
                app(CostingMethodSwitcher::class)->switchTo(CostingMethod::from($defaults[SettingKey::COSTING_METHOD->value]));
                $remainingDefaults = $defaults;
                unset($remainingDefaults[SettingKey::COSTING_METHOD->value]);

                $remainingDefaults = array_filter(
                    $remainingDefaults,
                    fn (string $key): bool => ! (SettingKey::tryFrom($key)?->isVendorOwned() ?? false),
                    ARRAY_FILTER_USE_KEY,
                );
                // Resetting must not cut off the website and branches.
                unset($remainingDefaults[SettingKey::WEB_API_KEY->value]);
                unset($remainingDefaults[SettingKey::WEBSITE_INTEGRATION_TOKEN->value]);

                $settingsService->setMultiple($remainingDefaults);
            });

            $this->mount();

            Notification::make()
                ->title('تم إعادة تعيين الإعدادات إلى القيم الافتراضية')
                ->body('تم إعادة تعيين جميع الإعدادات بنجاح')
                ->icon('heroicon-o-arrow-path')
                ->iconColor('success')
                ->send();

        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                foreach ($messages as $message) {
                    $this->addError($key, $message);
                }
            }

            Notification::make()
                ->title('خطأ في إعادة تعيين الإعدادات')
                ->body((string) (collect($e->errors())->flatten()->first() ?: 'حدث خطأ أثناء محاولة إعادة تعيين الإعدادات.'))
                ->icon('heroicon-o-x-circle')
                ->iconColor('danger')
                ->send();
        } catch (Exception $e) {
            Notification::make()
                ->title('خطأ في إعادة تعيين الإعدادات')
                ->body('حدث خطأ أثناء محاولة إعادة تعيين الإعدادات.')
                ->icon('heroicon-o-x-circle')
                ->iconColor('danger')
                ->send();
        }
    }

    public function testCashierPrinter(): void
    {
        try {
            $printService = app(PrintService::class);
            $printService->testCashierPrinter();

            Notification::make()
                ->title('تم إرسال الاختبار إلى الطابعة')
                ->body('تم إرسال اختبار الطباعة بنجاح. تحقق من الطابعة للتأكد من وصول الاختبار.')
                ->icon('heroicon-o-printer')
                ->iconColor('success')
                ->send();

        } catch (Exception $e) {
            Notification::make()
                ->title('فشل في اختبار الطابعة')
                ->body('حدث خطأ أثناء محاولة اختبار الطابعة: '.$e->getMessage())
                ->icon('heroicon-o-x-circle')
                ->iconColor('danger')
                ->send();
        }
    }

    /**
     * Options for the KDS sound selects: sound value => Arabic label.
     *
     * @return array<string, string>
     */
    private function kdsSoundOptions(): array
    {
        return collect(KdsSound::cases())
            ->mapWithKeys(fn (KdsSound $sound): array => [$sound->value => $sound->getLabel()])
            ->all();
    }

    public function runCycleDiagnosis(): void
    {
        $cycleDetector = app(RecipeCycleDetectionService::class);
        $cycles = $cycleDetector->findAllCycles();
        $totalManufactured = Product::where('type', ProductType::Manufactured)->count();

        $this->cycleDiagnosisResult = [
            'checked_at' => now()->format('Y-m-d H:i:s'),
            'checked_count' => $totalManufactured,
            'cycles' => $cycles,
        ];

        if (empty($cycles)) {
            Notification::make()
                ->title('الفحص سليم')
                ->body('لم يتم العثور على أي تبعيات دائرية في مكونات المنتجات المصنعة.')
                ->success()
                ->send();
        } else {
            Notification::make()
                ->title('تم اكتشاف تبعيات دائرية!')
                ->body('تم العثور على '.count($cycles).' تبعية دائرية في مكونات المنتجات المصنعة.')
                ->danger()
                ->persistent()
                ->send();
        }
    }

    public function fixCyclicDependenciesAction(): void
    {
        $cycleDetector = app(RecipeCycleDetectionService::class);
        $fixedCount = $cycleDetector->fixSelfReferencingComponents();

        $this->runCycleDiagnosis();

        Notification::make()
            ->title('تم الإصلاح بنجاح')
            ->body("تم حذف {$fixedCount} من المكونات الدائرية غير الصالحة.")
            ->success()
            ->send();
    }

    protected function getFormActions(): array
    {
        $actions = [
            Action::make('save')
                ->label('حفظ الإعدادات')
                ->icon('heroicon-m-check')
                ->color('primary')
                ->action('save'),

            Action::make('testPrinter')
                ->label('اختبار الطابعة')
                ->icon('heroicon-m-printer')
                ->color('info')
                ->action('testCashierPrinter'),

            Action::make('reset')
                ->label('إعادة تعيين للافتراضي')
                ->icon('heroicon-m-arrow-path')
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('إعادة تعيين الإعدادات')
                ->modalDescription('هل أنت متأكد من أنك تريد إعادة تعيين جميع الإعدادات إلى القيم الافتراضية؟ سيتم فقدان التغييرات الحالية.')
                ->modalSubmitActionLabel('نعم، إعادة تعيين')
                ->action('resetToDefaults'),

        ];

        return $actions;
    }
}
