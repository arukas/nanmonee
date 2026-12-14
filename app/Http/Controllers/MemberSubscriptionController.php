<?php

namespace App\Http\Controllers;

use App\Enums\NodeProtocol;
use App\Http\Requests\RotateMemberCredentialRequest;
use App\Models\MemberCredential;
use App\Services\MemberUsageService;
use App\Services\MemberCredentialService;
use App\Services\NodeAccess;
use App\Subscriptions\AgeEncryption;
use App\Subscriptions\SubscriptionDomains;
use App\Subscriptions\SubscriptionFormat;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MemberSubscriptionController extends Controller
{
    public function show(Request $request, NodeAccess $access, MemberUsageService $usage): Response
    {
        abort_unless($request->isSecure(), 400);

        return DB::transaction(function () use ($request, $access, $usage): Response {
            $member = $request->user()->load(['assignment', 'credential']);
            $summary = $usage->summary($member);
            $assignment = $summary['assignment'];
            $credential = $member->credential;
            $nodes = $credential && $summary['active'] ? $access->nodes($credential) : new Collection();
            $protocols = $nodes->map(fn ($node) => NodeProtocol::tryFrom((string) $node->getRawOriginal('protocol')))->all();
            $supported = ! in_array(null, $protocols, true);
            $available = $nodes->isNotEmpty() && $supported;
            [$status, $description] = match (true) {
                $summary['weekly'] && ! $summary['active'] => [$summary['status'], $summary['description']],
                ! $assignment => ['未分配套餐', '请联系管理员分配套餐，之后即可获取订阅。'],
                (bool) $assignment->revoked_at => ['分配已撤销', '订阅下载已暂停，请联系管理员重新分配。'],
                $assignment->expires_at?->lte(now()) => ['分配已到期', '订阅下载已暂停，请联系管理员延期。'],
                $summary['remaining_bytes'] === 0
                    => ['额度已用尽', '订阅下载已暂停，请等待用量重置或联系管理员调整套餐。'],
                ! $credential => ['访问凭证尚未准备', '请联系管理员生成访问凭证；刷新页面不会自动生成。'],
                $nodes->isEmpty() => ['暂无可用节点', '当前没有共同启用访问组内的启用节点，请联系管理员。'],
                ! $supported => ['节点版本暂不支持', '当前授权节点的版本不受支持，请联系管理员检查；暂不提供订阅下载。'],
                $credential->subscription_formats === [] => ['订阅下载已关闭', '在下方订阅开关中选择需要开放的格式。'],
                default => ['订阅可用', '请将加密链接和配对的私钥分别填入客户端。'],
            };
            $domains = SubscriptionDomains::choices($summary['settings']);
            $selectedDomain = $request->query('domain');
            if (! in_array($selectedDomain, $domains, true)) {
                $selectedDomain = $domains[0];
            }
            $origin = 'https://'.$selectedDomain;
            $links = [];
            $downloads = [];
            $qxUnavailable = false;
            $plainSubstore = false;
            if ($available) {
                foreach (SubscriptionFormat::cases() as $format) {
                    if ($credential->allowsFormat($format->value) && array_any($protocols, $format->supports(...))) {
                        $downloads[$format->value] = $format;
                    }
                }
                $qxUnavailable = $credential->allowsFormat('qx') && ! isset($downloads['qx']);
                $plainSubstore = $credential->allowsFormat('sub-store') && ! $credential->substore_encrypted;
                if ($downloads !== [] || $plainSubstore) {
                    $links['auto'] = $origin.route('subscriptions.auto', ['token' => $credential->subscription_token], false);
                    $description = isset($downloads['v2rayn'])
                        ? '复制到客户端即可自动匹配格式。无法识别时返回 v2rayN 节点列表。'
                        : '复制到客户端即可自动匹配格式。v2rayN 已关闭，无法识别的客户端将被拒绝。';
                }
                $encryptedChannels = $credential->substore_encrypted ? ['mihomo-age', 'sub-store'] : ['mihomo-age'];
                foreach ($encryptedChannels as $channel) {
                    if ($credential->allowsFormat($channel)) {
                        $links[$channel] = $origin.route('subscriptions.scoped', ['channel' => $channel, 'credentialId' => $credential->id, 'token' => $credential->channelToken($channel)], false);
                    }
                }
                if ($qxUnavailable && $links === []) {
                    [$status, $description] = ['暂无兼容节点', '请在订阅开关中启用其他格式，或联系管理员调整节点。'];
                }
            }

            $businessTimezone = $summary['settings']->business_timezone;

            return response()->view('subscriptions.show', compact('credential', 'nodes', 'status', 'description', 'downloads', 'links', 'domains', 'selectedDomain', 'qxUnavailable', 'plainSubstore', 'businessTimezone'))
                ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')
                ->header('X-Content-Type-Options', 'nosniff');
        });
    }

    public function settings(Request $request): RedirectResponse
    {
        abort_unless($request->isSecure(), 400);
        $credential = $request->user()->credential()->firstOrFail();
        $data = $request->validate([
            'formats' => ['sometimes', 'array', 'list', 'max:'.count(MemberCredential::FORMAT_LABELS)],
            'formats.*' => ['required', 'string', 'distinct', Rule::in(array_keys(MemberCredential::FORMAT_LABELS))],
            'age_public_key' => ['bail', 'nullable', 'string', 'size:62', 'regex:/\Aage1[023456789acdefghjklmnpqrstuvwxyz]{58}\z/'],
            'substore_mode' => ['required', Rule::in(['plain', 'age'])],
            'settings_version' => ['required', 'integer', 'between:0,2147483646'],
        ], ['age_public_key.regex' => '请输入 age1 开头的 X25519 公钥。私钥只填在客户端。']);
        $formats = $data['formats'] ?? [];
        $key = $data['age_public_key'] ?? null;
        $substoreEncrypted = $data['substore_mode'] === 'age';
        if ($key === null && (in_array('mihomo-age', $formats, true) || ($substoreEncrypted && in_array('sub-store', $formats, true)))) {
            throw ValidationException::withMessages(['age_public_key' => '启用加密订阅前，请导入或生成一把公钥。']);
        }
        if ($key !== null && $key !== $credential->age_public_key) {
            AgeEncryption::validateRecipient($key);
        }

        $version = (int) $data['settings_version'];
        $saved = $request->user()->credential()->whereKey($credential->id)->where('settings_version', $version)->update([
            'subscription_formats' => json_encode($formats, JSON_THROW_ON_ERROR),
            'age_public_key' => $key,
            'substore_encrypted' => $substoreEncrypted,
            'settings_version' => $version + 1,
        ]);
        if (! $saved) {
            throw ValidationException::withMessages(['settings_version' => '订阅设置已变更，请刷新页面后重新操作。']);
        }

        return redirect()->route('subscription.show')->with('status', '订阅设置已保存。');
    }

    public function rotate(RotateMemberCredentialRequest $request, MemberCredentialService $credentials): RedirectResponse
    {
        abort_unless($request->isSecure(), 400);
        $member = $request->user();
        $credentials->rotate($member, $member, (int) $request->validated('subscription_version'), (int) $request->validated('connection_version'));

        return redirect()->route('subscription.show')->with('status', '订阅令牌和连接凭证已重置。旧链接立即失效，请使用新链接重新导入订阅。节点同步后撤销旧连接身份，通信故障会延迟生效。');
    }
}
