<?php

namespace App\Filament\Pages;

use App\Enums\OptionalFeature;
use App\Services\CloudBackup\CloudBackupException;
use App\Services\CloudBackup\TurboAgentClient;
use App\Services\FeatureService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Throwable;

/**
 * Cloud backup control (vendor / "god mode" only, behind the CLOUD_BACKUP
 * feature). Shows the state reported by the turbo-agent on this machine and
 * sends it the enable / disable / back-up-now / check-now requests. Restore
 * is deliberately not here: it is done from the management system.
 */
class CloudBackupPage extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cloud-arrow-up';

    protected static ?string $navigationLabel = 'النسخ الاحتياطي السحابي';

    protected static ?string $title = 'النسخ الاحتياطي السحابي';

    protected static string|\UnitEnum|null $navigationGroup = 'إدارة النظام';

    protected static ?int $navigationSort = 102;

    protected static ?string $slug = 'cloud-backup';

    protected string $view = 'filament.pages.cloud-backup';

    /** @var array<string, mixed>|null */
    public ?array $status = null;

    public ?string $error = null;

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canAccess(): bool
    {
        return (auth()->user()?->can('vendor.console') ?? false)
            && app(FeatureService::class)->isEnabled(OptionalFeature::CLOUD_BACKUP);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        $this->refreshStatus();
    }

    public function refreshStatus(): void
    {
        abort_unless(static::canAccess(), 403);

        try {
            $this->status = app(TurboAgentClient::class)->status();
            $this->error = null;
        } catch (CloudBackupException $e) {
            $this->status = null;
            $this->error = $e->getMessage();
        }
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('enable')
                ->label('تفعيل النسخ')
                ->icon('heroicon-o-play')
                ->color('success')
                ->modalHeading('تفعيل النسخ الاحتياطي')
                ->modalSubmitActionLabel('تفعيل')
                ->schema([
                    Select::make('interval_minutes')
                        ->label('رفع التغييرات كل')
                        ->options([15 => '15 دقيقة', 30 => '30 دقيقة', 60 => '60 دقيقة'])
                        ->default(30)
                        ->required()
                        ->native(false),
                ])
                ->action(fn (array $data) => $this->run(
                    fn (string $by): string => app(TurboAgentClient::class)->enable((int) ($data['interval_minutes'] ?? 30), $by),
                    'تم إرسال أمر تفعيل النسخ',
                )),
            Action::make('disable')
                ->label('إيقاف النسخ')
                ->icon('heroicon-o-stop')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('إيقاف النسخ الاحتياطي')
                ->modalDescription('سيتوقف رفع النسخ إلى الخادم السحابي حتى يُفعَّل من جديد. هل تريد المتابعة؟')
                ->modalSubmitActionLabel('إيقاف')
                ->action(fn () => $this->run(
                    fn (string $by): string => app(TurboAgentClient::class)->disable($by),
                    'تم إرسال أمر إيقاف النسخ',
                )),
            Action::make('backupNow')
                ->label('نسخ الآن')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('primary')
                ->action(fn () => $this->run(
                    fn (string $by): string => app(TurboAgentClient::class)->backupNow($by),
                    'تم إرسال أمر النسخ الآن',
                )),
            Action::make('verifyNow')
                ->label('فحص الآن')
                ->icon('heroicon-o-shield-check')
                ->color('gray')
                ->action(fn () => $this->run(
                    fn (string $by): string => app(TurboAgentClient::class)->verifyNow($by),
                    'تم إرسال أمر الفحص',
                )),
        ];
    }

    /**
     * @param  callable(string): string  $send  sends the command, returns its id
     */
    private function run(callable $send, string $successTitle): void
    {
        abort_unless(static::canAccess(), 403);

        try {
            $send((string) auth()->user()?->name);

            Notification::make()->success()
                ->title($successTitle)
                ->body('يصل الأمر إلى برنامج النسخ خلال ثوانٍ، وتتحدّث الحالة في هذه الصفحة.')
                ->send();
        } catch (CloudBackupException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->danger()->title('تعذّر إرسال الأمر')->send();
        }

        $this->refreshStatus();
    }

    /**
     * @return array<string, mixed>
     */
    public function backup(): array
    {
        return (array) ($this->status['backup'] ?? []);
    }

    public function stateLabel(): string
    {
        $backup = $this->backup();
        if ($backup === []) {
            return 'متوقف';
        }
        $state = (string) ($backup['state'] ?? (($backup['enabled'] ?? false) ? 'active' : 'off'));

        return match ($state) {
            'off' => 'متوقف',
            'needs_restart' => 'بانتظار إعادة تشغيل قاعدة البيانات',
            'active' => 'يعمل',
            'error' => 'خطأ',
            'chain_mismatch' => 'تعارض في سلسلة النسخ (يلزم بدء سلسلة جديدة)',
            default => $state,
        };
    }

    public function stateColor(): string
    {
        return match ((string) ($this->backup()['state'] ?? 'off')) {
            'active' => 'success',
            'needs_restart' => 'warning',
            'error', 'chain_mismatch' => 'danger',
            default => 'gray',
        };
    }

    public function ago(?string $time): string
    {
        if ($time === null || $time === '') {
            return '—';
        }

        try {
            return Carbon::parse($time)->timezone(config('app.timezone'))->locale('ar')->diffForHumans();
        } catch (Throwable) {
            return '—';
        }
    }

    public function at(?string $time): string
    {
        if ($time === null || $time === '') {
            return '—';
        }

        try {
            return Carbon::parse($time)->timezone(config('app.timezone'))->format('Y-m-d H:i');
        } catch (Throwable) {
            return '—';
        }
    }

    public function size(?int $bytes): string
    {
        if ($bytes === null) {
            return '—';
        }
        $units = ['بايت', 'ك.ب', 'م.ب', 'ج.ب', 'ت.ب'];
        $value = (float) $bytes;
        $i = 0;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return rtrim(rtrim(number_format($value, 1), '0'), '.').' '.$units[$i];
    }

    public function verifyLabel(?string $status): string
    {
        return match ($status) {
            'match' => 'مطابق',
            'mismatch' => 'غير مطابق',
            'error' => 'خطأ',
            'waiting_shadow' => 'بانتظار المقارنة',
            null, '' => '—',
            default => $status,
        };
    }
}
