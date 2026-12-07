<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateTelegramStatusRequest;
use App\Http\Requests\UpdateTelegramTokenRequest;
use App\Models\TelegramChat;
use App\Models\TelegramDelivery;
use App\Models\SiteResetSetting;
use App\Models\TelegramSetting;
use App\Services\Telegram\TelegramActionResult;
use App\Services\Telegram\TelegramBot;
use App\Services\Telegram\TelegramChatService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TelegramSettingController extends Controller
{
    public function __construct(private readonly TelegramChatService $chats)
    {
    }

    public function edit(): View
    {
        $settings = TelegramSetting::current();
        $this->chats->syncSelected($settings);
        $chats = $this->chats->candidates();

        return view('settings.telegram', [
            'chats' => $chats,
            'selectedChat' => $chats->firstWhere('chat_id', $settings->announcement_chat_id),
            'settings' => $settings,
            'businessTimezone' => SiteResetSetting::findOrFail(1)->business_timezone,
            'environment' => [
                'enabled' => (bool) config('telegram.enabled'),
                'has_token' => config('telegram.bot_token') !== null,
                'group_id' => config('telegram.group_id'),
            ],
            'pendingDeliveries' => TelegramDelivery::query()
                ->whereIn('status', [TelegramDelivery::STATUS_PENDING, TelegramDelivery::STATUS_SENDING])
                ->count(),
            'recentDeliveries' => TelegramDelivery::query()->latest('id')->limit(10)->get(),
            'diagnostics' => session('telegram_diagnostics'),
        ]);
    }

    public function import(Request $request, TelegramBot $bot): RedirectResponse
    {
        return $this->redirect($bot->importFromEnvironment($request->user()));
    }

    public function updateToken(UpdateTelegramTokenRequest $request, TelegramBot $bot): RedirectResponse
    {
        return $this->redirect($bot->replaceToken($request->user(), $request->validated('token')));
    }

    public function updateStatus(UpdateTelegramStatusRequest $request, TelegramBot $bot): RedirectResponse
    {
        return $this->redirect($bot->setEnabled($request->user(), $request->boolean('enabled')));
    }

    public function updateSchedule(Request $request, TelegramBot $bot): RedirectResponse
    {
        $validated = $request->validate([
            'daily_report_time' => ['required', 'date_format:H:i'],
        ]);

        return $this->redirect($bot->setDailyReportTime($request->user(), $validated['daily_report_time']));
    }

    public function registerWebhook(Request $request, TelegramBot $bot): RedirectResponse
    {
        return $this->redirect($bot->registerWebhook($request->user()));
    }

    public function deleteWebhook(Request $request, TelegramBot $bot): RedirectResponse
    {
        return $this->redirect($bot->deleteWebhook($request->user()));
    }

    public function storeChat(Request $request, TelegramChatService $chats): RedirectResponse
    {
        $validated = $request->validate([
            'query' => ['required', 'string', 'max:100'],
        ]);

        $result = $chats->addManual($validated['query'], TelegramSetting::current());

        if ($result['code'] === TelegramChatService::INVALID_INPUT) {
            return redirect()->route('settings.telegram.edit')->withErrors(['query' => $result['message']]);
        }

        return $this->targetRedirect($result);
    }

    public function refreshChat(TelegramChat $telegramChat, TelegramChatService $chats): RedirectResponse
    {
        return $this->targetRedirect($chats->refresh($telegramChat, TelegramSetting::current()));
    }

    public function selectChat(Request $request, TelegramChat $telegramChat, TelegramChatService $chats): RedirectResponse
    {
        return $this->targetRedirect($chats->select($telegramChat, TelegramSetting::current(), $request->user()));
    }

    public function clearTarget(Request $request, TelegramChatService $chats): RedirectResponse
    {
        return $this->targetRedirect($chats->clear(TelegramSetting::current(), $request->user()));
    }

    public function diagnostics(Request $request, TelegramBot $bot): RedirectResponse
    {
        $result = $bot->runDiagnostics($request->user());
        $redirect = $this->redirect($result);

        return $result->ok ? $redirect->with('telegram_diagnostics', $result->data) : $redirect;
    }

    /**
     * @param  array{code: string, chat: TelegramChat|null, message: string}  $result
     */
    private function targetRedirect(array $result): RedirectResponse
    {
        $redirect = redirect()->route('settings.telegram.edit');

        return $result['code'] === TelegramChatService::OK
            ? $redirect->with('status', $result['message'])
            : $redirect->withErrors(['telegram_target' => $result['message']]);
    }

    private function redirect(TelegramActionResult $result): RedirectResponse
    {
        $redirect = redirect()->route('settings.telegram.edit');

        return $result->ok
            ? $redirect->with('status', $result->message)
            : $redirect->withErrors(['telegram' => $result->message]);
    }
}
