<?php

namespace App\Http\Controllers;

use App\Subscriptions\SubscriptionFormat;
use App\Subscriptions\SubscriptionTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SubscriptionTemplateController extends Controller
{
    public function edit(Request $request, SubscriptionFormat $format, SubscriptionTemplates $templates): Response
    {
        abort_unless($request->isSecure(), 400);

        $global = $request->user()->is_admin;
        $override = $templates->override($format, $global ? null : $request->user()->id);
        $body = $override ?? ($global ? null : $templates->override($format, null)) ?? $format->defaultTemplate();

        return response()->view('subscriptions.template', compact('format', 'global', 'override', 'body'))
            ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function save(Request $request, SubscriptionFormat $format, SubscriptionTemplates $templates): RedirectResponse
    {
        abort_unless($request->isSecure(), 400);

        $user = $request->user();
        $templates->saveChecked($format, $user->is_admin ? null : $user->id, $request->input('body'));

        return redirect()->route($user->is_admin ? 'settings.subscription-templates.edit' : 'subscription.templates.edit', $format->value)
            ->with('status', '订阅模板已保存，下次获取完整配置时生效。');
    }

    public function reset(Request $request, SubscriptionFormat $format, SubscriptionTemplates $templates): RedirectResponse
    {
        abort_unless($request->isSecure(), 400);

        $user = $request->user();
        $templates->reset($format, $user->is_admin ? null : $user->id);

        return redirect()->route($user->is_admin ? 'settings.subscription-templates.edit' : 'subscription.templates.edit', $format->value)
            ->with('status', $user->is_admin ? '已恢复内置模板。' : '已恢复全站默认模板。');
    }
}
