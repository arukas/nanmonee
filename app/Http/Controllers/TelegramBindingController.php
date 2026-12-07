<?php

namespace App\Http\Controllers;

use App\Models\TelegramBindingTicket;
use App\Models\TelegramSetting;
use App\Services\Telegram\TelegramBindingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TelegramBindingController extends Controller
{
    public function __construct(private readonly TelegramBindingService $bindings)
    {
    }

    public function show(Request $request): View
    {
        $settings = TelegramSetting::current();
        $binding = $this->bindings->bindingForUser($request->user());

        $state = $request->session()->get('telegram_ticket');
        $ticket = null;
        $token = null;

        if (is_array($state) && isset($state['id'], $state['token'])) {
            $ticket = TelegramBindingTicket::query()
                ->whereKey($state['id'])
                ->where('user_id', $request->user()->id)
                ->whereNull('used_at')
                ->first();

            if ($ticket === null || $ticket->isExpired()) {
                $request->session()->forget('telegram_ticket');
                $ticket = null;
            } else {
                $token = (string) $state['token'];
            }
        }

        return view('telegram.show', [
            'settings' => $settings,
            'binding' => $binding,
            'ticket' => $ticket,
            'token' => $token,
            'botReady' => $this->ready($settings),
            'ttlMinutes' => TelegramBindingService::TICKET_TTL_MINUTES,
        ]);
    }

    public function createTicket(Request $request): RedirectResponse
    {
        if (! $this->ready(TelegramSetting::current())) {
            return redirect()->route('telegram.show')
                ->withErrors(['telegram' => '站点尚未启用 Telegram Bot，暂时不能生成绑定票据。']);
        }

        $result = $this->bindings->createTicket($request->user());
        $request->session()->put('telegram_ticket', [
            'id' => $result['ticket']->id,
            'token' => $result['token'],
        ]);

        return redirect()->route('telegram.show')
            ->with('status', '绑定票据已生成，'.TelegramBindingService::TICKET_TTL_MINUTES.' 分钟内有效。');
    }

    public function confirm(Request $request, TelegramBindingTicket $ticket): RedirectResponse
    {
        abort_unless($ticket->user_id === $request->user()->id, 404);

        $result = $this->bindings->confirm($request->user(), $ticket->id);

        if ($result['code'] === TelegramBindingService::CONFIRM_BOUND) {
            $request->session()->forget('telegram_ticket');

            return redirect()->route('telegram.show')->with('status', 'Telegram 已绑定，默认接收日报与公告私聊。');
        }

        $message = match ($result['code']) {
            TelegramBindingService::CONFIRM_NOT_READY => '还没有收到 Telegram 的授权。请先在私聊中发送票据里的 /start 命令，再刷新本页。',
            TelegramBindingService::CONFIRM_EXPIRED => '绑定票据已过期，请重新生成。',
            TelegramBindingService::CONFIRM_CHAT_TAKEN => '该 Telegram 已绑定其他账号，请先在原账号解绑。',
            TelegramBindingService::CONFIRM_CONFLICT => '绑定发生冲突，请重新生成票据后再试。',
            default => '绑定票据无效，请重新生成。',
        };

        return back()->withErrors(['telegram' => $message]);
    }

    public function cancelTicket(Request $request): RedirectResponse
    {
        $this->bindings->cancelOpenTickets($request->user());
        $request->session()->forget('telegram_ticket');

        return redirect()->route('telegram.show')->with('status', '绑定票据已取消。');
    }

    public function updatePreferences(Request $request): RedirectResponse
    {
        $request->validate([
            'daily' => ['sometimes', 'boolean'],
            'announcement' => ['sometimes', 'boolean'],
        ]);

        $binding = $this->bindings->updatePreferences(
            $request->user(),
            $request->boolean('daily'),
            $request->boolean('announcement'),
        );

        if ($binding === null) {
            return back()->withErrors(['telegram' => '当前账号还没有绑定 Telegram。']);
        }

        return back()->with('status', '提醒偏好已保存。');
    }

    private function ready(TelegramSetting $settings): bool
    {
        return $settings->hasToken()
            && $settings->bot_username !== null
            && (bool) config('telegram.enabled')
            && $settings->is_enabled;
    }

    public function destroy(Request $request): RedirectResponse
    {
        $removed = $this->bindings->unbind($request->user());
        $request->session()->forget('telegram_ticket');

        return redirect()->route('telegram.show')
            ->with('status', $removed ? 'Telegram 已解绑，待发提醒不会再发送。' : '当前账号还没有绑定 Telegram。');
    }
}
