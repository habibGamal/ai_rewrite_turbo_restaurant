<?php

use App\Enums\OptionalFeature;
use App\Filament\Pages\CloudBackupPage;
use App\Filament\Pages\VendorConsole;
use App\Models\User;
use App\Services\CloudBackup\CloudBackupException;
use App\Services\CloudBackup\TurboAgentClient;
use App\Services\FeatureService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

beforeEach(function () {
    foreach (['access_admin_panel', 'manage_settings'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web'])->givePermissionTo(Permission::all());

    $this->keyFile = tempnam(sys_get_temp_dir(), 'agentkey');
    file_put_contents($this->keyFile, "secret-local-key\n");
    config([
        'services.turbo_agent.key_path' => $this->keyFile,
        'services.turbo_agent.base_url' => 'http://127.0.0.1:47200',
    ]);
});

afterEach(function () {
    @unlink($this->keyFile);
});

function cloudBackupStatus(array $overrides = []): array
{
    return array_replace_recursive([
        'agent_version' => '0.4.0',
        'connected' => true,
        'server_url' => 'https://ops.example.com',
        'backup' => [
            'enabled' => true,
            'state' => 'active',
            'interval_minutes' => 30,
            'last_confirmed_seq' => 247,
            'last_confirmed_at' => now()->subMinutes(5)->toIso8601String(),
            'waiting_pieces' => 2,
            'oldest_waiting_minutes' => 40,
            'current_upload' => ['seq' => 248, 'percent' => 60, 'kbps' => 120],
            'last_full' => ['kind' => 'db', 'id' => 'x', 'made_at' => '2026-12-18T01:00:00Z', 'size' => 83886080],
            'next_full_at' => '2026-12-25T01:00:00Z',
            'full_upload' => null,
            'last_error' => null,
        ],
        'last_verify' => ['at' => '2026-12-19T00:00:04Z', 'status' => 'match'],
    ], $overrides);
}

function enableCloudBackup(): void
{
    app(FeatureService::class)->enable(OptionalFeature::CLOUD_BACKUP);
}

it('keeps the cloud backup feature off by default', function () {
    expect(app(FeatureService::class)->isEnabled(OptionalFeature::CLOUD_BACKUP))->toBeFalse()
        ->and(OptionalFeature::CLOUD_BACKUP->label())->toBe('النسخ الاحتياطي السحابي');
});

it('shows the feature toggle in the vendor console', function () {
    actingAs(User::factory()->vendor()->create());

    livewire(VendorConsole::class)
        ->assertFormFieldExists('features.'.OptionalFeature::CLOUD_BACKUP->value);
});

it('renders the status the agent reports', function () {
    enableCloudBackup();
    Http::fake(['127.0.0.1:47200/local/v1/status' => Http::response(cloudBackupStatus())]);
    actingAs(User::factory()->vendor()->create());

    livewire(CloudBackupPage::class)
        ->assertSee('0.4.0')
        ->assertSee('متصل')
        ->assertSee('يعمل')
        ->assertSee('#247')
        ->assertSee('قطعة #248: 60%')
        ->assertSee('80 م.ب')
        ->assertSee('مطابق')
        ->assertSee('تفعيل النسخ')
        ->assertSee('نسخ الآن')
        ->assertSee('فحص الآن')
        ->assertSee('نظام الإدارة');

    Http::assertSent(fn (Request $r) => $r->method() === 'GET'
        && $r->url() === 'http://127.0.0.1:47200/local/v1/status'
        && $r->hasHeader('Authorization', 'Bearer secret-local-key'));
});

it('labels every backup state in Arabic', function () {
    enableCloudBackup();
    actingAs(User::factory()->vendor()->create());

    $labels = ['off' => 'متوقف', 'needs_restart' => 'بانتظار إعادة تشغيل', 'error' => 'خطأ', 'chain_mismatch' => 'تعارض'];
    $sequence = Http::sequence();
    foreach (array_keys($labels) as $state) {
        $sequence->push(cloudBackupStatus(['backup' => ['state' => $state]]));
    }
    Http::fake(['*' => $sequence]);

    foreach ($labels as $label) {
        livewire(CloudBackupPage::class)->assertSee($label);
    }
});

it('sends enable with the interval and the user name', function () {
    enableCloudBackup();
    Http::fake([
        '*/local/v1/status' => Http::response(cloudBackupStatus()),
        '*/local/v1/backup/enable' => Http::response(['command_id' => 'c1'], 202),
    ]);
    $vendor = User::factory()->vendor()->create();
    actingAs($vendor);

    livewire(CloudBackupPage::class)
        ->callAction('enable', ['interval_minutes' => 15])
        ->assertNotified('تم إرسال أمر تفعيل النسخ');

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/local/v1/backup/enable')
        && $r->method() === 'POST'
        && $r->hasHeader('Authorization', 'Bearer secret-local-key')
        && $r->data() === ['interval_minutes' => 15, 'by' => $vendor->name]);
});

it('posts disable, now and verify with an empty body plus by', function (string $action, string $path, string $title) {
    enableCloudBackup();
    Http::fake([
        '*/local/v1/status' => Http::response(cloudBackupStatus()),
        '*/local/v1/backup/*' => Http::response(['command_id' => 'c1'], 202),
    ]);
    $vendor = User::factory()->vendor()->create();
    actingAs($vendor);

    livewire(CloudBackupPage::class)->callAction($action)->assertNotified($title);

    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), $path)
        && $r->method() === 'POST'
        && $r->hasHeader('Authorization', 'Bearer secret-local-key')
        && $r->data() === ['by' => $vendor->name]);
})->with([
    ['disable', '/local/v1/backup/disable', 'تم إرسال أمر إيقاف النسخ'],
    ['backupNow', '/local/v1/backup/now', 'تم إرسال أمر النسخ الآن'],
    ['verifyNow', '/local/v1/backup/verify', 'تم إرسال أمر الفحص'],
]);

it('asks for confirmation before disabling', function () {
    enableCloudBackup();
    Http::fake(['*' => Http::response(cloudBackupStatus())]);
    actingAs(User::factory()->vendor()->create());

    livewire(CloudBackupPage::class)
        ->mountAction('disable')
        ->assertActionMounted('disable');

    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/backup/disable'));
});

it('maps agent failures to Arabic messages', function () {
    $client = app(TurboAgentClient::class);

    Http::fake([
        '*/local/v1/backup/now' => Http::response(['error' => 'busy'], 409),
        '*/local/v1/backup/disable' => Http::response(['error' => 'server_unreachable'], 503),
        '*/local/v1/backup/verify' => fn () => throw new ConnectionException('Connection refused'),
        '*/local/v1/status' => Http::response([], 401),
    ]);

    expect(fn () => $client->backupNow('x'))->toThrow(CloudBackupException::class, 'يوجد أمر مماثل قيد التنفيذ')
        ->and(fn () => $client->disable('x'))->toThrow(CloudBackupException::class, 'تعذّر الاتصال بخادم الإدارة')
        ->and(fn () => $client->verifyNow('x'))->toThrow(CloudBackupException::class, 'برنامج النسخ الاحتياطي لا يعمل')
        ->and(fn () => $client->status())->toThrow(CloudBackupException::class, 'غير صالح');
});

it('says the program is not installed when the key file is missing or empty', function () {
    Http::fake();
    $client = app(TurboAgentClient::class);

    config(['services.turbo_agent.key_path' => '/nonexistent/local.key']);
    expect(fn () => $client->status())->toThrow(CloudBackupException::class, 'برنامج النسخ الاحتياطي غير مثبت على هذا الجهاز');

    file_put_contents($this->keyFile, '');
    config(['services.turbo_agent.key_path' => $this->keyFile]);
    expect(fn () => $client->status())->toThrow(CloudBackupException::class, 'غير مثبت');

    Http::assertNothingSent();
});

it('shows the error on the page and in a notification', function () {
    enableCloudBackup();
    config(['services.turbo_agent.key_path' => '/nonexistent/local.key']);
    Http::fake();
    actingAs(User::factory()->vendor()->create());

    livewire(CloudBackupPage::class)
        ->assertSee('برنامج النسخ الاحتياطي غير مثبت على هذا الجهاز')
        ->callAction('backupNow')
        ->assertNotified('برنامج النسخ الاحتياطي غير مثبت على هذا الجهاز');
});

it('shows the busy message when an identical command is running', function () {
    enableCloudBackup();
    Http::fake([
        '*/local/v1/status' => Http::response(cloudBackupStatus()),
        '*/local/v1/backup/now' => Http::response(['error' => 'busy'], 409),
    ]);
    actingAs(User::factory()->vendor()->create());

    livewire(CloudBackupPage::class)->callAction('backupNow')->assertNotified('يوجد أمر مماثل قيد التنفيذ');
});

it('denies the page while the feature is off', function () {
    Http::fake();
    actingAs(User::factory()->vendor()->create());

    get(CloudBackupPage::getUrl())->assertNotFound();
    expect(CloudBackupPage::canAccess())->toBeFalse()
        ->and(CloudBackupPage::shouldRegisterNavigation())->toBeFalse();
    Http::assertNothingSent();
});

it('denies the customer admin even when the feature is on', function () {
    enableCloudBackup();
    Http::fake();
    actingAs(User::factory()->admin()->create());

    get(CloudBackupPage::getUrl())->assertForbidden();
    expect(CloudBackupPage::shouldRegisterNavigation())->toBeFalse();
    Http::assertNothingSent();
});

it('opens for the vendor when the feature is on and lists it in the menu', function () {
    enableCloudBackup();
    Http::fake(['*' => Http::response(cloudBackupStatus())]);
    actingAs(User::factory()->vendor()->create());

    get(CloudBackupPage::getUrl())->assertSuccessful()->assertSee('النسخ الاحتياطي السحابي');
    expect(CloudBackupPage::shouldRegisterNavigation())->toBeTrue();
});
