<?php

use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\VpsNetworkController;
use App\NodeApi\AuthenticateNode;
use App\NodeApi\AuthenticateVpsUpdater;
use App\NodeApi\HandshakeController;
use App\NodeApi\ProbeController;
use App\NodeApi\SyncController;
use App\NodeApi\SystemStatusController;
use App\NodeApi\TrafficReportController;
use App\NodeApi\UnlockController;
use App\NodeApi\UpdaterController;
use App\Subscriptions\SubscriptionFormat;
use Illuminate\Support\Facades\Route;

Route::get('subscriptions', [SubscriptionController::class, 'auto'])
    ->middleware('throttle:subscriptions')->name('subscriptions.auto');

Route::get('subscriptions/{format}', SubscriptionController::class)
    ->whereIn('format', array_column(SubscriptionFormat::cases(), 'value'))
    ->middleware('throttle:subscriptions')->name('subscriptions.export');

Route::get('subscriptions/{channel}/{credentialId}', [SubscriptionController::class, 'scoped'])
    ->whereIn('channel', ['mihomo-age', 'sub-store'])->where('credentialId', '[1-9][0-9]{0,17}')
    ->middleware('throttle:subscriptions')->name('subscriptions.scoped');

Route::get('subscriptions/qx/nodes', [SubscriptionController::class, 'quantumultNodes'])
    ->middleware('throttle:subscriptions')->name('subscriptions.qx.nodes');

Route::post('telegram/webhook', TelegramWebhookController::class)
    ->middleware('throttle:telegram-webhook')->name('telegram.webhook');

Route::post('vps/{vps}/network/v1/report', [VpsNetworkController::class, 'report'])
    ->where('vps', '[1-9][0-9]{0,17}')->middleware('throttle:20,1,vps-network-report:')->name('vps.network.report');

Route::middleware(['throttle:node-api-entry', AuthenticateNode::class])->prefix('node/v1')->group(function () {
    Route::post('handshake', HandshakeController::class)->name('node-api.handshake');
    Route::post('report', TrafficReportController::class)->name('node-api.report');
    Route::get('config', [SyncController::class, 'config'])->name('node-api.config');
    Route::get('users', [SyncController::class, 'users'])->name('node-api.users');
    Route::get('probes', [ProbeController::class, 'index'])->name('node-api.probes');
    Route::post('probes', [ProbeController::class, 'report'])->name('node-api.probes.report');
    Route::get('unlock', [UnlockController::class, 'task'])->name('node-api.unlock.task');
    Route::post('unlock', [UnlockController::class, 'report'])->name('node-api.unlock.report');
    Route::post('system', SystemStatusController::class)->name('node-api.system');
});

// The root-side updater has its own per-VPS token; it is not a node and never
// uses the node API group.
Route::middleware(['throttle:vps-updater-entry', AuthenticateVpsUpdater::class])->prefix('vps/updater/v1')->group(function () {
    Route::post('check', UpdaterController::class)->name('vps.updater.check');
});
