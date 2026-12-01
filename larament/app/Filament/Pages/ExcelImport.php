<?php

namespace App\Filament\Pages;

use App\Models\ExternalSeller;
use App\Services\FeatureService;
use App\Services\ImportStrategies\ImportStrategyInterface;
use App\Services\ImportStrategies\ImportStrategyManager;
use App\Services\ImportStrategies\OutsourceProductImportStrategy;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * @property Schema $form
 */
class ExcelImport extends Page implements HasForms
{
    use InteractsWithForms;

    public static function canAccess(): bool
    {
        return auth()->user()?->can('manage_excel_import') ?? false;
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-up-tray';

    protected static ?string $navigationLabel = 'رفع ملف Excel / JSON';

    protected static ?string $title = 'رفع ملف Excel / JSON';

    protected string $view = 'filament.pages.excel-import';

    protected static string|\UnitEnum|null $navigationGroup = 'إدارة النظام';

    public ?array $data = [];

    public ?array $analysisResult = null;

    public ?array $importResult = null;

    public function mount(): void
    {
        $this->form->fill([
            'import_type' => 'auto',
            'seller_id' => null,
        ]);
    }

    /**
     * Helper method to safely get the uploaded file or path from form data.
     */
    private function getUploadedFile(): mixed
    {
        $file = $this->data['excel_file'] ?? null;

        if (is_array($file)) {
            return array_values($file)[0] ?? null;
        }

        return $file;
    }

    private function isOutsourceSelected(?string $importType): bool
    {
        return $importType === OutsourceProductImportStrategy::KEY;
    }

    private function isOutsourceResult(?array $result): bool
    {
        return ($result['strategy'] ?? null) === OutsourceProductImportStrategy::KEY;
    }

    private function getStrategyDescription(?string $importType): ?string
    {
        if (empty($importType) || $importType === 'auto') {
            return null;
        }

        try {
            return app(ImportStrategyManager::class)->getStrategy($importType)->getDescription();
        } catch (Exception) {
            return null;
        }
    }

    private function resolveConfiguredStrategy(mixed $file): ImportStrategyInterface
    {
        $manager = app(ImportStrategyManager::class);
        $strategy = $manager->resolveStrategy($this->data['import_type'] ?? 'auto', $file);

        if ($strategy instanceof OutsourceProductImportStrategy) {
            $sellerId = ! empty($this->data['seller_id']) ? (int) $this->data['seller_id'] : null;
            $strategy->setSellerId($sellerId);
        }

        return $strategy;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('رفع ملف Excel / JSON')
                    ->description('اختر ملف Excel (.xlsx) أو ملف JSON (.json) لرفعه وتحليل بياناته مع اختيار نوع الاستيراد')
                    ->schema([
                        Select::make('import_type')
                            ->label('نوع الاستيراد')
                            ->options(fn () => app(ImportStrategyManager::class)->getStrategyOptions())
                            ->default('auto')
                            ->native(false)
                            ->live()
                            ->helperText(fn (Get $get): ?string => $this->getStrategyDescription($get('import_type')))
                            ->afterStateUpdated(function ($state) {
                                $this->analysisResult = null;
                                $this->importResult = null;

                                if (! $this->isOutsourceSelected($state)) {
                                    $this->data['seller_id'] = null;
                                }
                            }),

                        Placeholder::make('outsource_feature_notice')
                            ->hiddenLabel()
                            ->visible(fn (Get $get): bool => $this->isOutsourceSelected($get('import_type'))
                                && ! app(FeatureService::class)->outsourcedOrdersEnabled())
                            ->content(new HtmlString(
                                '<div class="p-3 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 dark:bg-amber-500/10 dark:border-amber-500/20 dark:text-amber-300 text-sm">'
                                .'تنبيه: ميزة البائعين الخارجيين (Outsourced Orders) غير مفعلة حالياً في النظام. يمكنك استيراد الأصناف الآن واستخدامها بمجرد تفعيل الميزة.'
                                .'</div>'
                            )),

                        Select::make('seller_id')
                            ->label('البائع الخارجي (اختياري)')
                            ->placeholder('اكتشاف تلقائي من الملف أو اختر بائعاً...')
                            ->options(fn () => ExternalSeller::query()->pluck('name', 'id'))
                            ->searchable()
                            ->native(false)
                            ->visible(fn (Get $get): bool => $this->isOutsourceSelected($get('import_type')))
                            ->helperText('إذا تُرِك فارغاً، سيتم استخدام بيانات البائع المحددة داخل الملف، أو إنشاء بائع جديد تلقائياً.')
                            ->live()
                            ->afterStateUpdated(function () {
                                $this->analysisResult = null;
                                $this->importResult = null;
                            }),

                        FileUpload::make('excel_file')
                            ->label('ملف Excel أو JSON')
                            ->acceptedFileTypes([
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/vnd.ms-excel',
                                'application/json',
                                'text/json',
                                'text/plain',
                                'text/x-json',
                            ])
                            ->maxSize(10240) // 10MB
                            ->directory('excel-imports')
                            ->preserveFilenames()
                            ->required()
                            ->multiple(false) // Ensure single file upload
                            ->live()
                            ->afterStateUpdated(function () {
                                $this->analysisResult = null;
                                $this->importResult = null;
                            }),

                        Actions::make([
                            Action::make('analyze')
                                ->label('تحليل الملف')
                                ->icon('heroicon-o-magnifying-glass')
                                ->color('info')
                                ->action('analyzeFile'),

                            Action::make('import')
                                ->label('استيراد البيانات')
                                ->icon('heroicon-o-arrow-down-tray')
                                ->color('success')
                                ->visible(fn () => ! empty($this->analysisResult) && ($this->analysisResult['success'] ?? false))
                                ->requiresConfirmation()
                                ->modalHeading('تأكيد الاستيراد')
                                ->modalDescription('هل أنت متأكد من أنك تريد استيراد هذه البيانات؟')
                                ->modalSubmitActionLabel('نعم، استيراد')
                                ->action('importData'),
                        ])->fullWidth(),
                    ]),

                Section::make('نتائج التحليل')
                    ->description('معلومات حول هيكل الملف والبيانات المكتشفة')
                    ->visible(fn () => ! empty($this->analysisResult))
                    ->schema([
                        Placeholder::make('analysis_info')
                            ->hiddenLabel()
                            ->content(fn () => new HtmlString(view(
                                $this->isOutsourceResult($this->analysisResult)
                                    ? 'filament.pages.partials.outsource-analysis-results'
                                    : 'filament.pages.partials.analysis-results',
                                ['analysisResult' => $this->analysisResult]
                            )->render())),
                    ]),

                Section::make('نتائج الاستيراد')
                    ->description('تفاصيل عملية الاستيراد')
                    ->visible(fn () => ! empty($this->importResult))
                    ->schema([
                        Placeholder::make('import_info')
                            ->label('')
                            ->content(fn () => new HtmlString(view(
                                $this->isOutsourceResult($this->importResult)
                                    ? 'filament.pages.partials.outsource-import-results'
                                    : 'filament.pages.partials.import-results',
                                ['importResult' => $this->importResult]
                            )->render())),
                    ]),
            ])
            ->statePath('data');
    }

    public function analyzeFile(): void
    {
        $this->validate();

        $file = $this->getUploadedFile();

        if (! $file) {
            Notification::make()
                ->title('خطأ')
                ->body('يرجى اختيار ملف أولاً')
                ->danger()
                ->send();

            return;
        }

        try {
            $strategy = $this->resolveConfiguredStrategy($file);
            $this->analysisResult = $strategy->analyzeStructure($file);

            if ($this->analysisResult['success']) {
                if ($strategy instanceof OutsourceProductImportStrategy) {
                    $count = $this->analysisResult['total_products'] ?? 0;
                    $sellerName = $this->analysisResult['seller']['name'] ?? 'غير محدد';

                    Notification::make()
                        ->title('نجح التحليل')
                        ->body("تم العثور على {$count} صنف للبائع '{$sellerName}'.")
                        ->success()
                        ->send();
                } else {
                    Notification::make()
                        ->title('نجح التحليل')
                        ->body('تم تحليل الملف بنجاح (الاستراتيجية: '.$strategy->getLabel().')')
                        ->success()
                        ->send();
                }
            } else {
                Notification::make()
                    ->title('خطأ في التحليل')
                    ->body($this->analysisResult['error'] ?? 'خطأ غير معروف أثناء تحليل الملف')
                    ->danger()
                    ->send();
            }
        } catch (Exception $e) {
            Notification::make()
                ->title('خطأ')
                ->body('حدث خطأ أثناء تحليل الملف: '.$e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function importData(): void
    {
        $file = $this->getUploadedFile();

        if (! $file) {
            Notification::make()
                ->title('خطأ')
                ->body('يرجى اختيار ملف أولاً')
                ->danger()
                ->send();

            return;
        }

        try {
            $strategy = $this->resolveConfiguredStrategy($file);
            $this->importResult = $strategy->import($file);

            if ($this->importResult['success']) {
                $imported = $this->importResult['imported_count'];
                $errors = $this->importResult['error_count'];

                if ($strategy instanceof OutsourceProductImportStrategy) {
                    $sellerName = $this->importResult['seller']['name'] ?? '';
                    $body = "تم استيراد {$imported} صنف بنجاح للبائع '{$sellerName}'".($errors > 0 ? " مع {$errors} خطأ" : '');
                } else {
                    $body = "تم استيراد {$imported} سجل بنجاح".($errors > 0 ? " مع {$errors} خطأ" : '');
                }

                Notification::make()
                    ->title('نجح الاستيراد')
                    ->body($body)
                    ->success()
                    ->send();
            } else {
                Notification::make()
                    ->title('خطأ في الاستيراد')
                    ->body($this->importResult['error'] ?? 'خطأ غير معروف أثناء استيراد البيانات')
                    ->danger()
                    ->send();
            }
        } catch (Exception $e) {
            Notification::make()
                ->title('خطأ')
                ->body('حدث خطأ أثناء استيراد البيانات: '.$e->getMessage())
                ->danger()
                ->send();
        }
    }
}
