<?php

namespace App\Http\Controllers;

use App\Subscriptions\SubscriptionFormat;
use App\Subscriptions\SubscriptionTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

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

        $body = $request->validate(
            ['body' => ['bail', 'required', 'string', 'max:65536', 'regex:/\A[^\x00]*\z/u']],
            ['body.*' => '请输入最多 65,536 字符的 UTF-8 配置模板。']
        )['body'];
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        if (substr_count($body, '{{nodes}}') !== 1 || ! $this->hasNodeSlot($format, $body)) {
            throw ValidationException::withMessages(['body' => '请检查配置格式，并在指定位置保留一个节点占位符。']);
        }

        $user = $request->user();
        $templates->save($format, $user->is_admin ? null : $user->id, rtrim($body, "\n")."\n");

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

    private function hasNodeSlot(SubscriptionFormat $format, string $body): bool
    {
        if ($format === SubscriptionFormat::Mihomo) {
            return preg_match('/^proxies:[ \t]*\{\{nodes\}\}[ \t]*(?:#.*)?$/m', $body) === 1;
        }

        if ($format === SubscriptionFormat::QuantumultX) {
            return preg_match('/^[ \t]*\[server_local\][ \t]*\n(?:(?![ \t]*\[)[^\n]*\n)*[ \t]*\{\{nodes\}\}[ \t]*$/m', $body) === 1;
        }

        // Two entries expose slots that accept one JSON value but cannot accept a list.
        $parse = fn (string $nodes) => json_decode(strtr($body, [
            '{{nodes}}' => $nodes,
            '{{node_names}}' => '"first test node","second test node"',
        ]));
        $outbounds = $parse('true,true')->outbounds ?? null;
        $comparison = $parse('false,false')->outbounds ?? null;
        if (! is_array($outbounds) || ! is_array($comparison)) {
            return false;
        }

        foreach ($outbounds as $index => $value) {
            if ($value === true && ($outbounds[$index + 1] ?? null) === true
                && $comparison[$index] === false && $comparison[$index + 1] === false) {
                return true;
            }
        }

        return false;
    }
}
