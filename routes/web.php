<?php

use App\Http\Controllers\AccessGroupController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AdminMcpTokenController;
use App\Http\Controllers\CertificateController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MemberAssignmentController;
use App\Http\Controllers\MemberUsageController;
use App\Http\Controllers\MemberCredentialController;
use App\Http\Controllers\MemberSubscriptionController;
use App\Http\Controllers\NodeController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\ProbeTargetController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SiteResetSettingController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\SubscriptionDomainController;
use App\Http\Controllers\SubscriptionTemplateController;
use App\Http\Controllers\TelegramBindingController;
use App\Http\Controllers\TelegramSettingController;
use App\Http\Controllers\TrafficHistoryController;
use App\Http\Controllers\OperationHistoryController;
use App\Http\Controllers\VpsController;
use App\Http\Controllers\VpsUpgradeController;
use App\Http\Controllers\VpsNetworkController;
use App\Http\Controllers\VpsOutboundRuleController;
use App\Http\Controllers\VpsUnlockController;
use App\Models\AccessGroup;
use App\Models\Announcement;
use App\Models\Certificate;
use App\Models\Node;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Models\Vps;
use App\Subscriptions\SubscriptionFormat;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route(auth()->guest() ? 'login' : (auth()->user()->is_admin ? 'members.index' : 'usage'));
})->name('home');

Route::middleware('guest')->group(function () {
    Route::view('/login', 'auth.login')->name('login');
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:login');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
    Route::view('/account', 'account')->name('account');
    Route::get('/usage', [MemberUsageController::class, 'index'])->name('usage');
    Route::get('/subscription', [MemberSubscriptionController::class, 'show'])->can('viewSubscription', User::class)->name('subscription.show');
    Route::get('/subscription/download/{format}', [SubscriptionController::class, 'download'])
        ->whereIn('format', array_column(SubscriptionFormat::cases(), 'value'))
        ->can('viewSubscription', User::class)->middleware('throttle:subscriptions')->name('subscription.download');
    Route::put('/subscription/settings', [MemberSubscriptionController::class, 'settings'])
        ->can('viewSubscription', User::class)->middleware('throttle:20,1')->name('subscription.settings');
    Route::put('/subscription/reset', [MemberSubscriptionController::class, 'rotate'])
        ->can('viewSubscription', User::class)->middleware('throttle:10,1')->name('subscription.reset');
    Route::prefix('subscription/templates')->name('subscription.templates.')->can('viewSubscription', User::class)->group(function () {
        $templateFormats = array_column(SubscriptionFormat::templateCases(), 'value');
        Route::get('/{format}', [SubscriptionTemplateController::class, 'edit'])->whereIn('format', $templateFormats)->name('edit');
        Route::put('/{format}', [SubscriptionTemplateController::class, 'save'])->whereIn('format', $templateFormats)->name('save');
        Route::delete('/{format}', [SubscriptionTemplateController::class, 'reset'])->whereIn('format', $templateFormats)->name('reset');
    });
    Route::get('/traffic', [TrafficHistoryController::class, 'index'])->name('traffic.history');
    Route::view('/help', 'help')->name('help');
    Route::get('/operations', [OperationHistoryController::class, 'index'])->can('viewAny', User::class)->name('operations.index');
    Route::get('/operations/failures', [OperationHistoryController::class, 'failures'])->can('viewAny', User::class)->name('operations.failures');
    Route::get('/operations/subscriptions', [OperationHistoryController::class, 'subscriptions'])->can('viewAny', User::class)->name('operations.subscriptions');
    Route::get('/password', [PasswordController::class, 'edit'])->name('password.edit');
    Route::put('/password', [PasswordController::class, 'update'])->name('password.update');

    Route::prefix('settings/mcp')->name('settings.mcp.')->can('viewAny', User::class)->group(function () {
        Route::get('/', [AdminMcpTokenController::class, 'index'])->name('index');
        Route::post('/', [AdminMcpTokenController::class, 'store'])->middleware('throttle:10,1,admin-mcp-issue:')->name('store');
        Route::patch('/{token}/renew', [AdminMcpTokenController::class, 'renew'])->whereNumber('token')->name('renew');
        Route::delete('/{token}', [AdminMcpTokenController::class, 'destroy'])->whereNumber('token')->name('destroy');
    });

    Route::get('/settings/reset', [SiteResetSettingController::class, 'edit'])->can('update', SiteResetSetting::class)->name('settings.reset.edit');
    Route::put('/settings/reset', [SiteResetSettingController::class, 'update'])->can('update', SiteResetSetting::class)->name('settings.reset.update');
    Route::prefix('settings/subscription-domains')->name('settings.subscription-domains.')->can('update', SiteResetSetting::class)->group(function () {
        Route::get('/', [SubscriptionDomainController::class, 'edit'])->name('edit');
        Route::put('/', [SubscriptionDomainController::class, 'update'])->name('update');
    });
    Route::prefix('settings/subscription-templates')->name('settings.subscription-templates.')->can('viewAny', User::class)->group(function () {
        $templateFormats = array_column(SubscriptionFormat::templateCases(), 'value');
        Route::get('/{format}', [SubscriptionTemplateController::class, 'edit'])->whereIn('format', $templateFormats)->name('edit');
        Route::put('/{format}', [SubscriptionTemplateController::class, 'save'])->whereIn('format', $templateFormats)->name('save');
        Route::delete('/{format}', [SubscriptionTemplateController::class, 'reset'])->whereIn('format', $templateFormats)->name('reset');
    });

    Route::prefix('settings/telegram')->name('settings.telegram.')->group(function () {
        Route::get('/', [TelegramSettingController::class, 'edit'])->can('view', TelegramSetting::class)->name('edit');
        Route::post('/import', [TelegramSettingController::class, 'import'])->can('update', TelegramSetting::class)->name('import');
        Route::put('/token', [TelegramSettingController::class, 'updateToken'])->can('update', TelegramSetting::class)->name('token.update');
        Route::patch('/status', [TelegramSettingController::class, 'updateStatus'])->can('update', TelegramSetting::class)->name('status');
        Route::patch('/schedule', [TelegramSettingController::class, 'updateSchedule'])->can('update', TelegramSetting::class)->name('schedule.update');
        Route::put('/webhook', [TelegramSettingController::class, 'registerWebhook'])->can('update', TelegramSetting::class)->name('webhook.update');
        Route::delete('/webhook', [TelegramSettingController::class, 'deleteWebhook'])->can('update', TelegramSetting::class)->name('webhook.delete');
        Route::post('/diagnostics', [TelegramSettingController::class, 'diagnostics'])->can('update', TelegramSetting::class)->name('diagnostics');
        Route::post('/chats', [TelegramSettingController::class, 'storeChat'])->can('update', TelegramSetting::class)->name('chats.store');
        Route::post('/chats/{telegramChat}/refresh', [TelegramSettingController::class, 'refreshChat'])->can('update', TelegramSetting::class)->name('chats.refresh');
        Route::put('/chats/{telegramChat}/select', [TelegramSettingController::class, 'selectChat'])->can('update', TelegramSetting::class)->name('chats.select');
        Route::delete('/target', [TelegramSettingController::class, 'clearTarget'])->can('update', TelegramSetting::class)->name('target.clear');
    });

    Route::get('/telegram', [TelegramBindingController::class, 'show'])->name('telegram.show');
    Route::post('/telegram/ticket', [TelegramBindingController::class, 'createTicket'])->middleware('throttle:telegram-ticket')->name('telegram.ticket');
    Route::delete('/telegram/ticket', [TelegramBindingController::class, 'cancelTicket'])->name('telegram.ticket.cancel');
    Route::post('/telegram/ticket/{ticket}/confirm', [TelegramBindingController::class, 'confirm'])->name('telegram.confirm');
    Route::patch('/telegram/preferences', [TelegramBindingController::class, 'updatePreferences'])->name('telegram.preferences');
    Route::post('/telegram/test', [TelegramBindingController::class, 'sendTest'])
        ->middleware('throttle:6,1,telegram-test:')->name('telegram.test');
    Route::delete('/telegram', [TelegramBindingController::class, 'destroy'])->name('telegram.unbind');

    Route::prefix('announcements')->name('announcements.')->group(function () {
        Route::get('/', [AnnouncementController::class, 'index'])->can('viewAny', Announcement::class)->name('index');
        Route::get('/create', [AnnouncementController::class, 'create'])->can('create', Announcement::class)->name('create');
        Route::post('/', [AnnouncementController::class, 'store'])->can('create', Announcement::class)->name('store');
        Route::get('/{announcement}/edit', [AnnouncementController::class, 'edit'])->can('update', 'announcement')->name('edit');
        Route::put('/{announcement}', [AnnouncementController::class, 'update'])->can('update', 'announcement')->name('update');
        Route::patch('/{announcement}/publication', [AnnouncementController::class, 'updatePublication'])->can('update', 'announcement')->name('publication');
    });

    Route::prefix('probes')->name('probes.')->middleware('can:viewAny,'.Node::class)->group(function () {
        Route::get('/', [ProbeTargetController::class, 'index'])->name('index');
        Route::post('/', [ProbeTargetController::class, 'store'])->name('store');
        Route::put('/{probeTarget}', [ProbeTargetController::class, 'update'])->name('update');
        Route::delete('/{probeTarget}', [ProbeTargetController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('vps')->name('vps.')->group(function () {
        Route::get('/', [VpsController::class, 'index'])->can('viewAny', Vps::class)->name('index');
        Route::get('/create', [VpsController::class, 'create'])->can('create', Vps::class)->name('create');
        Route::get('/outbound-rules', [VpsOutboundRuleController::class, 'edit'])->can('viewAny', Vps::class)->name('outbound-rules.edit');
        Route::put('/outbound-rules', [VpsOutboundRuleController::class, 'update'])->can('create', Vps::class)->name('outbound-rules.update');
        Route::post('/', [VpsController::class, 'store'])->can('create', Vps::class)->name('store');
        Route::get('/{vps}', [VpsController::class, 'show'])->can('view', 'vps')->name('show');
        Route::get('/{vps}/edit', [VpsController::class, 'edit'])->can('update', 'vps')->name('edit');
        Route::put('/{vps}', [VpsController::class, 'update'])->can('update', 'vps')->name('update');
        Route::post('/{vps}/sync-observed-address', [VpsController::class, 'syncObservedAddress'])->can('update', 'vps')->name('sync-observed-address');
        Route::patch('/{vps}/status', [VpsController::class, 'updateStatus'])->can('update', 'vps')->name('status');
        Route::post('/{vps}/network/refresh', [VpsNetworkController::class, 'refresh'])->can('update', 'vps')->name('network.refresh');
        Route::post('/{vps}/network/probe', [VpsNetworkController::class, 'download'])->can('update', 'vps')->name('network.download');
        Route::post('/{vps}/unlock/refresh', [VpsUnlockController::class, 'refresh'])->can('update', 'vps')->name('unlock.refresh');
        Route::get('/{vps}/nodes/create', [NodeController::class, 'createForVps'])->can('create', Node::class)->name('nodes.create');
        Route::post('/{vps}/upgrade', [VpsUpgradeController::class, 'request'])->can('update', 'vps')->name('upgrade.request');
        Route::post('/{vps}/upgrade/cancel', [VpsUpgradeController::class, 'cancel'])->can('update', 'vps')->name('upgrade.cancel');
        Route::post('/{vps}/updater/install-script', [VpsUpgradeController::class, 'installScript'])->can('update', 'vps')->name('updater.install');
    });

    Route::resource('rule-sets', \App\Http\Controllers\OutboundRuleSetController::class)
        ->except('show')->middleware('can:viewAny,'.Vps::class);

    Route::prefix('releases')->name('releases.')->middleware('can:viewAny,'.Vps::class)->group(function () {
        Route::get('/', [VpsUpgradeController::class, 'releases'])->name('index');
        Route::post('/', [VpsUpgradeController::class, 'storeRelease'])->name('store');
        Route::post('/sync', [VpsUpgradeController::class, 'syncReleases'])->name('sync');
        Route::put('/{nodeRelease}', [VpsUpgradeController::class, 'updateRelease'])->name('update');
        Route::patch('/{nodeRelease}/retire', [VpsUpgradeController::class, 'retire'])->name('retire');
    });

    Route::prefix('certificates')->name('certificates.')->group(function () {
        Route::get('/', [CertificateController::class, 'index'])->can('viewAny', Certificate::class)->name('index');
        Route::get('/create', [CertificateController::class, 'create'])->can('create', Certificate::class)->name('create');
        Route::post('/', [CertificateController::class, 'store'])->can('create', Certificate::class)->name('store');
        Route::get('/{certificate}/edit', [CertificateController::class, 'edit'])->can('update', 'certificate')->name('edit');
        Route::put('/{certificate}', [CertificateController::class, 'update'])->can('update', 'certificate')->name('update');
        Route::post('/{certificate}/renew', [CertificateController::class, 'renew'])->can('update', 'certificate')->name('renew');
        Route::delete('/{certificate}', [CertificateController::class, 'destroy'])->can('delete', 'certificate')->name('destroy');
    });

    Route::post('/vps/{vps}/nodes', [NodeController::class, 'store'])->can('create', Node::class)->name('nodes.store');

    Route::prefix('nodes')->name('nodes.')->group(function () {
        Route::get('/', [NodeController::class, 'index'])->can('viewAny', Node::class)->name('index');
        Route::get('/create', [NodeController::class, 'create'])->can('create', Node::class)->name('create');
        Route::get('/{node}/edit', [NodeController::class, 'edit'])->can('update', 'node')->name('edit');
        Route::put('/{node}', [NodeController::class, 'update'])->can('update', 'node')->name('update');
        Route::patch('/{node}/status', [NodeController::class, 'updateStatus'])->can('update', 'node')->name('status');
        Route::put('/{node}/api-key', [NodeController::class, 'updateApiKey'])->can('update', 'node')->name('api-key.update');
        Route::get('/{node}/deploy', [NodeController::class, 'deploy'])->can('update', 'node')->name('deploy');
        Route::get('/{node}/install.sh', [NodeController::class, 'installScript'])->can('update', 'node')->name('install');
        Route::get('/{node}/api-config', [NodeController::class, 'downloadApiConfig'])->can('update', 'node')->name('api-config');
    });

    Route::prefix('plans')->name('plans.')->group(function () {
        Route::get('/', [PlanController::class, 'index'])->can('viewAny', Plan::class)->name('index');
        Route::get('/create', [PlanController::class, 'create'])->can('create', Plan::class)->name('create');
        Route::post('/', [PlanController::class, 'store'])->can('create', Plan::class)->name('store');
        Route::get('/{plan}/edit', [PlanController::class, 'edit'])->can('update', 'plan')->name('edit');
        Route::put('/{plan}', [PlanController::class, 'update'])->can('update', 'plan')->name('update');
        Route::patch('/{plan}/status', [PlanController::class, 'updateStatus'])->can('update', 'plan')->name('status');
    });

    Route::prefix('access-groups')->name('access-groups.')->group(function () {
        Route::get('/', [AccessGroupController::class, 'index'])->can('viewAny', AccessGroup::class)->name('index');
        Route::get('/create', [AccessGroupController::class, 'create'])->can('create', AccessGroup::class)->name('create');
        Route::post('/', [AccessGroupController::class, 'store'])->can('create', AccessGroup::class)->name('store');
        Route::get('/{accessGroup}/edit', [AccessGroupController::class, 'edit'])->can('update', 'accessGroup')->name('edit');
        Route::put('/{accessGroup}', [AccessGroupController::class, 'update'])->can('update', 'accessGroup')->name('update');
        Route::patch('/{accessGroup}/status', [AccessGroupController::class, 'updateStatus'])->can('update', 'accessGroup')->name('status');
    });

    Route::prefix('members')->name('members.')->group(function () {
        Route::get('/', [MemberController::class, 'index'])->can('viewAny', User::class)->name('index');
        Route::view('/create', 'members.create')->can('create', User::class)->name('create');
        Route::post('/', [MemberController::class, 'store'])->can('create', User::class)->name('store');
        Route::get('/{member}/edit', [MemberController::class, 'edit'])->can('update', 'member')->name('edit');
        Route::get('/{member}/usage', [MemberUsageController::class, 'show'])->can('update', 'member')->name('usage');
        Route::get('/{member}/credentials', [MemberCredentialController::class, 'show'])->can('update', 'member')->name('credentials.show');
        Route::post('/{member}/credentials/tokens', [MemberCredentialController::class, 'showTokens'])->can('update', 'member')
            ->middleware('throttle:10,1')->name('credentials.tokens');
        Route::post('/{member}/credentials', [MemberCredentialController::class, 'store'])->can('update', 'member')->name('credentials.store');
        Route::put('/{member}/credentials/reset', [MemberCredentialController::class, 'rotate'])->can('update', 'member')->name('credentials.reset');
        Route::get('/{member}/assignment', [MemberAssignmentController::class, 'edit'])->can('update', 'member')->name('assignment.edit');
        Route::put('/{member}/assignment', [MemberAssignmentController::class, 'update'])->can('update', 'member')->name('assignment.update');
        Route::delete('/{member}/assignment', [MemberAssignmentController::class, 'revoke'])->can('update', 'member')->name('assignment.revoke');
        Route::post('/{member}/assignment/usage/reset', [MemberAssignmentController::class, 'resetUsage'])->can('update', 'member')->name('assignment.usage.reset');
        Route::patch('/{member}/status', [MemberController::class, 'updateStatus'])->can('update', 'member')->name('status');
        Route::put('/{member}/password', [MemberController::class, 'resetPassword'])->can('update', 'member')->name('password');
    });
});
