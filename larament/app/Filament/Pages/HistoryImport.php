<?php

namespace App\Filament\Pages;

use App\Enums\HistoryImportAction;
use App\Enums\HistoryImportStatus;
use App\Jobs\RunHistoryImport;
use App\Models\HistoryImportRun;
use App\Models\User;
use App\Services\HistoryImport\HistoryImportHelper;
use App\Services\HistoryImport\ReportWriter;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Vendor-only page for `pos:import-history`: upload the old POS workbook,
 * run a dry run or the import as a queued job ({@see RunHistoryImport}),
 * watch progress, read the result and errors, and roll back or push a
 * finished import. The customer's admin gets 403 and never sees it.
 *
 * @property Schema $form
 */
class HistoryImport extends Page implements HasForms, HasTable
{
    use InteractsWithForms;
    use InteractsWithTable;

    /** Upload limit in kilobytes; real files are 20-30 MB. */
    public const MAX_UPLOAD_KB = 51200;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-archive-box-arrow-down';

    protected static ?string $navigationLabel = 'استيراد سجل الطلبات القديم';

    protected static ?string $title = 'استيراد سجل الطلبات القديم';

    protected static string|\UnitEnum|null $navigationGroup = 'إدارة النظام';

    protected static ?int $navigationSort = 102;

    protected static ?string $slug = 'history-import';

    protected string $view = 'filament.pages.history-import';

    public ?array $data = [];

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can('vendor.history_import') ?? false;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->form->fill([
            'create_missing' => false,
            'user_id' => HistoryImportHelper::defaultUserId(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('ملف سجل الطلبات')
                    ->description('ارفع ملف الإكسل المطابق للنموذج، ثم شغّل الفحص التجريبي أولًا. تعمل كل عملية في الخلفية، ويمكنك متابعة تقدمها في الجدول أدناه.')
                    ->schema([
                        FileUpload::make('file')
                            ->label('ملف الإكسل (.xlsx)')
                            ->disk('local')
                            ->directory('history-import/uploads')
                            ->visibility('private')
                            ->acceptedFileTypes([
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/zip',
                                'application/octet-stream',
                            ])
                            ->maxSize(self::MAX_UPLOAD_KB)
                            ->storeFileNamesIn('original_name')
                            ->helperText(fn (): string => $this->uploadLimitText())
                            ->required(),

                        Toggle::make('create_missing')
                            ->label('إنشاء الأصناف غير المطابقة')
                            ->helperText('تُنشأ الأصناف غير الموجودة أصنافًا غير مفعّلة في تصنيف «'.HistoryImportHelper::LEGACY_CATEGORY.'» بدلًا من رفض الاستيراد.'),

                        Select::make('user_id')
                            ->label('المستخدم المسؤول عن الورديات المستوردة')
                            ->options(fn (): array => User::query()->orderBy('id')->pluck('name', 'id')->all())
                            ->searchable()
                            ->native(false)
                            ->helperText('عند تركه فارغًا يُستخدم أول مستخدم بصلاحية المدير.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function dryRunAction(): Action
    {
        return Action::make('dryRun')
            ->label('فحص تجريبي')
            ->icon('heroicon-o-magnifying-glass')
            ->color('info')
            ->action(fn () => $this->start(HistoryImportAction::DRY_RUN));
    }

    public function importAction(): Action
    {
        return Action::make('import')
            ->label('استيراد')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('تأكيد الاستيراد')
            ->modalDescription('ستُكتب الطلبات والورديات والعملاء من الملف في قاعدة البيانات. يُنصح بتشغيل الفحص التجريبي أولًا. هل تريد المتابعة؟')
            ->modalSubmitActionLabel('نعم، استيراد')
            ->action(fn () => $this->start(HistoryImportAction::IMPORT));
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadTemplate')
                ->label('تحميل ملف النموذج')
                ->icon('heroicon-o-document-arrow-down')
                ->color('gray')
                ->action(fn (): BinaryFileResponse => $this->downloadTemplate()),

            Action::make('rollbackRun')
                ->label('تراجع عن استيراد')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('warning')
                ->schema([
                    Select::make('run')
                        ->label('عملية الاستيراد')
                        ->options(fn (): array => $this->runLogOptions(forPush: false))
                        ->native(false)
                        ->required()
                        ->helperText('يُحذف ما أنشأته العملية من ورديات وطلبات وعملاء وأصناف. تراجع عن الأحدث أولًا.'),
                ])
                ->modalHeading('تراجع عن عملية استيراد')
                ->modalSubmitActionLabel('تراجع')
                ->action(fn (array $data) => $this->startForRun(HistoryImportAction::ROLLBACK, (string) $data['run'])),

            Action::make('pushRun')
                ->label('إرسال إلى المنصة')
                ->icon('heroicon-o-cloud-arrow-up')
                ->color('gray')
                ->schema([
                    Select::make('run')
                        ->label('عملية الاستيراد')
                        ->options(fn (): array => $this->runLogOptions(forPush: true))
                        ->native(false)
                        ->required()
                        ->helperText('تنبيه: الإرسال إلى المنصة المركزية نهائي، ولا يمكن التراجع عن العملية بعده.'),
                ])
                ->modalHeading('إرسال عملية استيراد إلى المنصة المركزية')
                ->modalSubmitActionLabel('إرسال')
                ->action(fn (array $data) => $this->startForRun(HistoryImportAction::PUSH, (string) $data['run'])),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('العمليات')
            ->query(HistoryImportRun::query()->with('creator')->latest('id'))
            ->poll(fn (): ?string => HistoryImportRun::query()->whereIn('status', [HistoryImportStatus::QUEUED->value, HistoryImportStatus::RUNNING->value])->exists() ? '3s' : null)
            ->columns([
                TextColumn::make('id')->label('#'),
                TextColumn::make('action')->label('العملية')->badge()
                    ->formatStateUsing(fn (HistoryImportAction $state): string => $state->label())
                    ->color(fn (HistoryImportAction $state): string => $state->color()),
                TextColumn::make('status')->label('الحالة')->badge()
                    ->formatStateUsing(fn (HistoryImportStatus $state, HistoryImportRun $record): string => $record->isStale() ? 'متوقفة' : $state->label())
                    ->color(fn (HistoryImportStatus $state, HistoryImportRun $record): string => $record->isStale() ? 'danger' : $state->color())
                    ->description(fn (HistoryImportRun $record): ?string => $record->status === HistoryImportStatus::QUEUED
                        ? 'بانتظار عامل الطوابير'
                        : $record->phaseLabel()),
                TextColumn::make('progress')->label('التقدم')
                    ->state(fn (HistoryImportRun $record): ?string => $record->progressPercent() !== null ? $record->progressPercent().'%' : null)
                    ->placeholder('—'),
                TextColumn::make('target')->label('الملف / معرف التشغيل')
                    ->state(fn (HistoryImportRun $record): ?string => $record->original_name ?? $record->import_run_id)
                    ->description(fn (HistoryImportRun $record): ?string => $record->original_name !== null ? $record->import_run_id : null)
                    ->wrap(),
                TextColumn::make('message')->label('النتيجة')->wrap()->limit(120)->placeholder('—'),
                TextColumn::make('creator.name')->label('بواسطة')->placeholder('—'),
                TextColumn::make('created_at')->label('البدء')->dateTime('Y-m-d H:i'),
                TextColumn::make('finished_at')->label('الانتهاء')->dateTime('Y-m-d H:i')->placeholder('—'),
            ])
            ->recordActions([
                Action::make('details')
                    ->label('التفاصيل')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(fn (HistoryImportRun $record): string => $record->action->label().' #'.$record->id)
                    ->modalContent(fn (HistoryImportRun $record) => view('filament.pages.partials.history-import-run', ['run' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('إغلاق')
                    ->modalWidth('5xl'),

                Action::make('downloadErrors')
                    ->label('ملف الأخطاء')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->color('danger')
                    ->visible(fn (HistoryImportRun $record): bool => $this->reportExists($record->errors_report_path))
                    ->action(fn (HistoryImportRun $record): BinaryFileResponse => $this->downloadReport($record->errors_report_path, "errors-{$record->id}.xlsx")),

                Action::make('downloadUnmatched')
                    ->label('الأصناف غير المطابقة')
                    ->icon('heroicon-o-question-mark-circle')
                    ->color('warning')
                    ->visible(fn (HistoryImportRun $record): bool => $this->reportExists($record->unmatched_report_path))
                    ->action(fn (HistoryImportRun $record): BinaryFileResponse => $this->downloadReport($record->unmatched_report_path, "unmatched-products-{$record->id}.xlsx")),

                Action::make('importChecked')
                    ->label('استيراد هذا الملف')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->visible(fn (HistoryImportRun $record): bool => $record->action === HistoryImportAction::DRY_RUN
                        && $record->status === HistoryImportStatus::SUCCEEDED
                        && ! (bool) ($record->summary['blocking'] ?? true)
                        && $record->file_path !== null
                        && Storage::disk('local')->exists($record->file_path))
                    ->requiresConfirmation()
                    ->modalHeading('تأكيد الاستيراد')
                    ->modalDescription('سيُستورد الملف الذي نجح فحصه التجريبي بالخيارات نفسها. هل تريد المتابعة؟')
                    ->modalSubmitActionLabel('نعم، استيراد')
                    ->action(fn (HistoryImportRun $record) => $this->importCheckedFile($record)),

                Action::make('cancel')
                    ->label('إلغاء')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (HistoryImportRun $record): bool => $record->status === HistoryImportStatus::QUEUED || $record->isStale())
                    ->requiresConfirmation()
                    ->modalDescription('تُلغى العملية إذا لم تبدأ بعد، أو تُعلَّم متوقفة إذا توقف تنفيذها دون استجابة.')
                    ->action(fn (HistoryImportRun $record) => $this->cancel($record)),
            ])
            ->paginated([10, 25, 50]);
    }

    public function start(HistoryImportAction $action): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->refuseWhenBusy()) {
            return;
        }

        $data = $this->form->getState();
        $path = $data['file'] ?? null;
        if (is_array($path)) {
            $path = array_values($path)[0] ?? null;
        }

        if (! is_string($path) || $path === '') {
            Notification::make()->danger()->title('يُرجى رفع ملف الإكسل أولًا.')->send();

            return;
        }

        $originalName = $data['original_name'] ?? null;
        if (is_array($originalName)) {
            $originalName = array_values($originalName)[0] ?? null;
        }

        $this->queue($action, [
            'file_path' => $path,
            'original_name' => is_string($originalName) ? $originalName : basename($path),
            'options' => [
                'create_missing' => (bool) ($data['create_missing'] ?? false),
                'user_id' => isset($data['user_id']) && $data['user_id'] !== '' ? (int) $data['user_id'] : null,
            ],
        ]);

        // The stored upload stays on the run; the next run needs a new one.
        $this->form->fill([
            'create_missing' => (bool) ($data['create_missing'] ?? false),
            'user_id' => $data['user_id'] ?? null,
        ]);
    }

    public function startForRun(HistoryImportAction $action, string $runId): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->refuseWhenBusy()) {
            return;
        }

        if (! array_key_exists($runId, $this->runLogOptions($action === HistoryImportAction::PUSH))) {
            Notification::make()->danger()->title('عملية الاستيراد المحددة غير متاحة لهذا الإجراء.')->send();

            return;
        }

        $this->queue($action, ['import_run_id' => $runId]);
    }

    public function importCheckedFile(HistoryImportRun $dryRun): void
    {
        abort_unless(static::canAccess(), 403);

        if ($this->refuseWhenBusy()) {
            return;
        }

        $this->queue(HistoryImportAction::IMPORT, [
            'file_path' => $dryRun->file_path,
            'original_name' => $dryRun->original_name,
            'options' => $dryRun->options,
        ]);
    }

    public function cancel(HistoryImportRun $run): void
    {
        abort_unless(static::canAccess(), 403);

        $cancelled = HistoryImportRun::query()
            ->whereKey($run->id)
            ->where('status', HistoryImportStatus::QUEUED->value)
            ->update([
                'status' => HistoryImportStatus::CANCELLED->value,
                'message' => 'أُلغيت العملية قبل بدء تنفيذها.',
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

        if ($cancelled === 0 && $run->fresh()?->isStale()) {
            $run->forceFill([
                'status' => HistoryImportStatus::FAILED,
                'message' => 'توقفت العملية دون استجابة (ربما أُعيد تشغيل عامل الطوابير أو نفدت الذاكرة). راجع سجل التشغيل قبل إعادة المحاولة.',
                'finished_at' => now(),
            ])->save();
        }

        Notification::make()->success()->title('تم تحديث حالة العملية.')->send();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function queue(HistoryImportAction $action, array $attributes): void
    {
        $run = HistoryImportRun::query()->create([
            ...$attributes,
            'action' => $action,
            'status' => HistoryImportStatus::QUEUED,
            'created_by' => auth()->id(),
        ]);

        RunHistoryImport::dispatch($run->id);
        $this->pruneOldUploads();

        $this->resetTable();

        Notification::make()
            ->success()
            ->title('بدأت العملية في الخلفية: '.$action->label())
            ->body('تابع تقدمها ونتيجتها في جدول العمليات.')
            ->send();
    }

    /**
     * Uploads of finished runs older than a week (dry runs that were never
     * imported) are removed; a successful import removes its own upload.
     */
    private function pruneOldUploads(): void
    {
        HistoryImportRun::query()
            ->whereNotNull('file_path')
            ->whereNotIn('status', [HistoryImportStatus::QUEUED->value, HistoryImportStatus::RUNNING->value])
            ->where('created_at', '<', now()->subDays(7))
            ->each(function (HistoryImportRun $run): void {
                $stillUsed = HistoryImportRun::query()
                    ->where('file_path', $run->file_path)
                    ->where('created_at', '>=', now()->subDays(7))
                    ->exists();

                if (! $stillUsed) {
                    Storage::disk('local')->delete((string) $run->file_path);
                }
            });
    }

    private function refuseWhenBusy(): bool
    {
        if (! HistoryImportRun::query()->active()->exists()) {
            return false;
        }

        Notification::make()
            ->warning()
            ->title('توجد عملية قيد التنفيذ أو في الانتظار.')
            ->body('انتظر انتهاءها أو ألغِها قبل بدء عملية جديدة.')
            ->send();

        return true;
    }

    /**
     * Import run logs a rollback or a push can use, keyed by run id.
     *
     * @return array<string, string>
     */
    public function runLogOptions(bool $forPush): array
    {
        $options = [];

        foreach (HistoryImportHelper::listRunLogs() as $log) {
            if (! empty($log['rolled_back_at']) || ! empty($log['pushed_at'])) {
                continue;
            }

            $from = $log['date_range']['from'] ?? '؟';
            $to = $log['date_range']['to'] ?? '؟';
            $orders = $log['counts']['orders'] ?? 0;
            $options[(string) $log['run_id']] = "{$log['run_id']} — من {$from} إلى {$to} — {$orders} طلب";
        }

        return $options;
    }

    public function uploadLimitText(): string
    {
        $limits = [
            'upload_max_filesize' => ini_parse_quantity((string) ini_get('upload_max_filesize')),
            'post_max_size' => ini_parse_quantity((string) ini_get('post_max_size')),
        ];
        $serverLimit = min(array_filter($limits, fn (int $bytes): bool => $bytes > 0) ?: [PHP_INT_MAX]);
        $maxMb = (int) (self::MAX_UPLOAD_KB / 1024);

        $text = "الحد الأقصى لحجم الملف {$maxMb} ميجابايت.";

        if ($serverLimit < self::MAX_UPLOAD_KB * 1024) {
            $serverMb = round($serverLimit / 1048576, 1);
            $text .= " تنبيه: إعدادات PHP على الخادم تسمح برفع {$serverMb} ميجابايت فقط (upload_max_filesize و post_max_size)؛ ارفعها إلى 64M على الأقل.";
        }

        return $text;
    }

    private function downloadTemplate(): BinaryFileResponse
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'history-template-'.Str::random(12).'.xlsx';
        app(ReportWriter::class)->writeTemplate($path);

        return response()->download($path, 'history-import-template.xlsx')->deleteFileAfterSend();
    }

    private function reportExists(?string $path): bool
    {
        return $path !== null && Storage::disk('local')->exists($path);
    }

    private function downloadReport(?string $path, string $name): BinaryFileResponse
    {
        abort_unless(static::canAccess() && $this->reportExists($path), 404);

        return response()->download(Storage::disk('local')->path((string) $path), $name);
    }
}
