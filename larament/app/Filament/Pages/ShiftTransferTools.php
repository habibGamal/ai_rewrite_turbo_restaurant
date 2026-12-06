<?php

namespace App\Filament\Pages;

use App\Models\Order;
use App\Models\Shift;
use App\Models\ShiftTransfer;
use App\Models\User;
use App\Services\ShiftTransfer\ShiftTransferException;
use App\Services\ShiftTransfer\ShiftTransferService;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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
use Illuminate\Support\Carbon;

/**
 * Vendor-only page «تقسيم الورديات ونقل الطلبات»: cut a closed shift in two at
 * a chosen time, or move chosen orders between two closed shifts. Both show a
 * preview first, need a reason, are logged in `shift_transfers`, and can be
 * undone from the history table. The customer's admin gets 403.
 *
 * @property Schema $splitForm
 * @property Schema $moveForm
 */
class ShiftTransferTools extends Page implements HasForms, HasTable
{
    use InteractsWithForms;
    use InteractsWithTable;

    public const TAB_SPLIT = 'split';

    public const TAB_MOVE = 'move';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-scissors';

    protected static ?string $navigationLabel = 'تقسيم الورديات ونقل الطلبات';

    protected static ?string $title = 'تقسيم الورديات ونقل الطلبات';

    protected static string|\UnitEnum|null $navigationGroup = 'إدارة النظام';

    protected static ?int $navigationSort = 103;

    protected static ?string $slug = 'shift-transfer';

    protected string $view = 'filament.pages.shift-transfer';

    public string $activeTab = self::TAB_SPLIT;

    /** @var array<string, mixed>|null */
    public ?array $splitData = [];

    /** @var array<string, mixed>|null */
    public ?array $moveData = [];

    /** @var array<string, mixed>|null */
    public ?array $splitPreview = null;

    /** @var array<string, mixed>|null */
    public ?array $movePreview = null;

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can('vendor.shift_transfer') ?? false;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->splitForm->fill();
        $this->moveForm->fill();
    }

    /**
     * @return array<string>
     */
    protected function getForms(): array
    {
        return ['splitForm', 'moveForm'];
    }

    public function splitForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('تقسيم وردية')
                    ->description('تُنقل كل السجلات التي سُجّلت بعد وقت القطع (الطلبات والمدفوعات والمصروفات والإيرادات والمرتجعات وسجل العمليات) إلى وردية جديدة، وتُعاد النقدية للورديتين. لا تتغير أرقام الطلبات ولا كميات المخزون.')
                    ->schema([
                        Select::make('shift_id')
                            ->label('الوردية المغلقة')
                            ->options(fn (): array => $this->shiftOptions())
                            ->searchable()
                            ->native(false)
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set): void {
                                $this->splitPreview = null;
                                $shift = $state !== null ? Shift::query()->find((int) $state) : null;
                                $set('cut_at', $shift !== null ? app(ShiftTransferService::class)->suggestCut($shift)?->format('Y-m-d H:i:s') : null);
                            }),

                        DateTimePicker::make('cut_at')
                            ->label('وقت القطع')
                            ->seconds(false)
                            ->native(false)
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn () => $this->splitPreview = null)
                            ->helperText('الوقت المقترح: أطول فترة توقف بين الطلبات. يمكنك تعديله بالدقيقة.'),

                        Select::make('new_cashier_id')
                            ->label('كاشير الوردية الجديدة (اختياري)')
                            ->options(fn (): array => $this->userOptions())
                            ->searchable()
                            ->native(false)
                            ->live()
                            ->afterStateUpdated(fn () => $this->splitPreview = null)
                            ->helperText('عند تركه فارغًا يكون صاحب أول طلب بعد وقت القطع.'),

                        Textarea::make('reason')
                            ->label('سبب التقسيم')
                            ->rows(2)
                            ->maxLength(1000),
                    ]),
            ])
            ->statePath('splitData');
    }

    public function moveForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('نقل طلبات')
                    ->description('يُنقل كل طلب مع دفعاته ومرتجعاته وتحصيلاته وسجل عملياته المسجلة في الوردية المصدر. يمكن نقل الطلبات المكتملة أو الملغاة فقط.')
                    ->schema([
                        Select::make('source_id')
                            ->label('الوردية المصدر')
                            ->options(fn (): array => $this->shiftOptions())
                            ->searchable()
                            ->native(false)
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (callable $set): void {
                                $this->movePreview = null;
                                $set('order_ids', []);
                            }),

                        CheckboxList::make('order_ids')
                            ->label('الطلبات')
                            ->options(fn (): array => $this->orderOptions())
                            ->searchable()
                            ->bulkToggleable()
                            ->columns(1)
                            ->live()
                            ->afterStateUpdated(fn () => $this->movePreview = null)
                            ->visible(fn (): bool => filled($this->moveData['source_id'] ?? null)),

                        Select::make('target_id')
                            ->label('الوردية الهدف')
                            ->options(fn (): array => $this->shiftOptions((int) ($this->moveData['source_id'] ?? 0)))
                            ->searchable()
                            ->native(false)
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn () => $this->movePreview = null),

                        Textarea::make('reason')
                            ->label('سبب النقل')
                            ->rows(2)
                            ->maxLength(1000),
                    ]),
            ])
            ->statePath('moveData');
    }

    public function previewSplitAction(): Action
    {
        return Action::make('previewSplit')
            ->label('معاينة التقسيم')
            ->icon('heroicon-o-magnifying-glass')
            ->color('info')
            ->action(fn () => $this->previewSplit());
    }

    public function executeSplitAction(): Action
    {
        return Action::make('executeSplit')
            ->label('تنفيذ التقسيم')
            ->icon('heroicon-o-scissors')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('تأكيد تقسيم الوردية')
            ->modalDescription('ستُنقل السجلات التي بعد وقت القطع إلى وردية جديدة وتُعاد نقدية الورديتين. يمكن التراجع عن التقسيم ما دامت الورديتان لم تتغيرا. هل تريد المتابعة؟')
            ->modalSubmitActionLabel('نعم، نفّذ التقسيم')
            ->visible(fn (): bool => $this->splitPreview !== null)
            ->action(fn () => $this->executeSplit());
    }

    public function previewMoveAction(): Action
    {
        return Action::make('previewMove')
            ->label('معاينة النقل')
            ->icon('heroicon-o-magnifying-glass')
            ->color('info')
            ->action(fn () => $this->previewMove());
    }

    public function executeMoveAction(): Action
    {
        return Action::make('executeMove')
            ->label('تنفيذ النقل')
            ->icon('heroicon-o-arrows-right-left')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('تأكيد نقل الطلبات')
            ->modalDescription('ستُنقل الطلبات المحددة مع سجلاتها إلى الوردية الهدف وتُعاد نقدية الورديتين. يمكن التراجع عن النقل ما دامت الورديتان لم تتغيرا. هل تريد المتابعة؟')
            ->modalSubmitActionLabel('نعم، نفّذ النقل')
            ->visible(fn (): bool => $this->movePreview !== null)
            ->action(fn () => $this->executeMove());
    }

    public function previewSplit(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->attempt(function (): void {
            [$shift, $cut, $cashier] = $this->splitInput();
            $this->splitPreview = app(ShiftTransferService::class)->previewSplit($shift, $cut, $cashier)->toArray();
        }, fn () => $this->splitPreview = null);
    }

    public function executeSplit(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->attempt(function (): void {
            [$shift, $cut, $cashier] = $this->splitInput();
            $transfer = app(ShiftTransferService::class)->split($shift, $cut, (string) ($this->splitData['reason'] ?? ''), $cashier, auth()->user());

            $this->splitPreview = null;
            $this->splitForm->fill();
            $this->resetTable();

            Notification::make()->success()
                ->title('تم تقسيم الوردية.')
                ->body("أُنشئت الوردية رقم {$transfer->target_shift_id} من الوردية رقم {$transfer->source_shift_id}. يمكنك التراجع من سجل العمليات.")
                ->send();
        });
    }

    public function previewMove(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->attempt(function (): void {
            [$source, $target, $ids] = $this->moveInput();
            $this->movePreview = app(ShiftTransferService::class)->previewMove($source, $target, $ids)->toArray();
        }, fn () => $this->movePreview = null);
    }

    public function executeMove(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->attempt(function (): void {
            [$source, $target, $ids] = $this->moveInput();
            $transfer = app(ShiftTransferService::class)->moveOrders($source, $target, $ids, (string) ($this->moveData['reason'] ?? ''), auth()->user());

            $this->movePreview = null;
            $this->moveForm->fill();
            $this->resetTable();

            Notification::make()->success()
                ->title('تم نقل الطلبات.')
                ->body("نُقلت الطلبات من الوردية رقم {$transfer->source_shift_id} إلى الوردية رقم {$transfer->target_shift_id}. يمكنك التراجع من سجل العمليات.")
                ->send();
        });
    }

    public function undo(ShiftTransfer $transfer): void
    {
        abort_unless(static::canAccess(), 403);

        $this->attempt(function () use ($transfer): void {
            app(ShiftTransferService::class)->undo($transfer, auth()->user());
            $this->splitPreview = null;
            $this->movePreview = null;
            $this->resetTable();

            Notification::make()->success()->title('تم التراجع عن العملية وأُعيدت الورديتان كما كانتا.')->send();
        });
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('سجل العمليات')
            ->query(ShiftTransfer::query()->with('user')->latest('id'))
            ->columns([
                TextColumn::make('id')->label('#'),
                TextColumn::make('kind')->label('العملية')->badge()
                    ->formatStateUsing(fn (string $state): string => $state === ShiftTransfer::KIND_SPLIT ? 'تقسيم وردية' : 'نقل طلبات')
                    ->color(fn (string $state): string => $state === ShiftTransfer::KIND_SPLIT ? 'warning' : 'info'),
                TextColumn::make('source_shift_id')->label('الوردية المصدر')->prefix('#'),
                TextColumn::make('target_shift_id')->label('الوردية الهدف')->prefix('#'),
                TextColumn::make('cut_at')->label('وقت القطع')->dateTime('Y-m-d H:i')->placeholder('—'),
                TextColumn::make('reason')->label('السبب')->wrap()->limit(80),
                TextColumn::make('user.name')->label('المنفّذ')->placeholder('—'),
                TextColumn::make('created_at')->label('التاريخ')->dateTime('Y-m-d H:i'),
                TextColumn::make('undone_at')->label('التراجع')->dateTime('Y-m-d H:i')->placeholder('لم يُتراجع عنها'),
            ])
            ->recordActions([
                Action::make('undo')
                    ->label('التراجع')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('warning')
                    ->visible(fn (ShiftTransfer $record): bool => ! $record->isUndone())
                    ->requiresConfirmation()
                    ->modalHeading('التراجع عن العملية')
                    ->modalDescription('تُعاد الورديتان وكل السجلات المنقولة كما كانت قبل العملية، وتُحذف الوردية التي أنشأها التقسيم. يُرفض التراجع إن تغيرت إحدى الورديتين بعد العملية.')
                    ->modalSubmitActionLabel('نعم، تراجع')
                    ->action(fn (ShiftTransfer $record) => $this->undo($record)),
            ])
            ->paginated([10, 25, 50]);
    }

    /**
     * @return array{0: Shift, 1: Carbon, 2: int|null}
     */
    private function splitInput(): array
    {
        $data = $this->splitForm->getState();

        $shift = Shift::query()->find((int) ($data['shift_id'] ?? 0));
        if ($shift === null) {
            throw new ShiftTransferException('اختر الوردية المراد تقسيمها.');
        }

        if (blank($data['cut_at'] ?? null)) {
            throw new ShiftTransferException('حدّد وقت القطع.');
        }

        return [
            $shift,
            Carbon::parse($data['cut_at'], config('app.timezone')),
            filled($data['new_cashier_id'] ?? null) ? (int) $data['new_cashier_id'] : null,
        ];
    }

    /**
     * @return array{0: Shift, 1: Shift, 2: list<int>}
     */
    private function moveInput(): array
    {
        $data = $this->moveForm->getState();

        $source = Shift::query()->find((int) ($data['source_id'] ?? 0));
        $target = Shift::query()->find((int) ($data['target_id'] ?? 0));
        if ($source === null || $target === null) {
            throw new ShiftTransferException('اختر الوردية المصدر والوردية الهدف.');
        }

        return [$source, $target, array_map('intval', $data['order_ids'] ?? [])];
    }

    /**
     * Run an action, showing a refusal of the service as a notification.
     */
    private function attempt(callable $callback, ?callable $onFailure = null): void
    {
        try {
            $callback();
        } catch (ShiftTransferException $e) {
            if ($onFailure !== null) {
                $onFailure();
            }

            Notification::make()->danger()->title($e->getMessage())->send();
        }
    }

    /**
     * Closed shifts, newest first.
     *
     * @return array<int, string>
     */
    private function shiftOptions(?int $except = null): array
    {
        return Shift::query()
            ->with('user:id,name')
            ->withCount('orders')
            ->where('closed', true)
            ->whereNotNull('end_at')
            ->when($except, fn ($query) => $query->whereKeyNot($except))
            ->orderByDesc('start_at')
            ->limit(200)
            ->get()
            ->mapWithKeys(fn (Shift $shift): array => [
                $shift->getKey() => sprintf(
                    '#%d — %s — %s ← %s — %d طلب',
                    $shift->getKey(),
                    $shift->user->name ?? '—',
                    $shift->start_at?->format('Y-m-d H:i'),
                    $shift->end_at?->format('Y-m-d H:i'),
                    $shift->orders_count,
                ),
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function userOptions(): array
    {
        return User::query()->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * The final orders of the chosen source shift.
     *
     * @return array<int, string>
     */
    private function orderOptions(): array
    {
        $sourceId = (int) ($this->moveData['source_id'] ?? 0);
        if ($sourceId === 0) {
            return [];
        }

        return Order::query()
            ->where('shift_id', $sourceId)
            ->orderBy('order_number')
            ->orderBy('id')
            ->limit(2000)
            ->get()
            ->mapWithKeys(fn (Order $order): array => [
                $order->getKey() => sprintf(
                    '#%s — %s — %s — %s — %s',
                    $order->order_number ?? $order->getKey(),
                    $order->getOrderTypeLabel(),
                    $order->created_at?->format('Y-m-d H:i'),
                    number_format((float) $order->total, 2),
                    $order->status->getLabel(),
                ),
            ])
            ->all();
    }
}
