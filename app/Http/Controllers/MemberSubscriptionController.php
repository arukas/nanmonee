<?php

namespace App\Http\Controllers;

use App\Enums\NodeProtocol;
use App\Http\Requests\RotateMemberCredentialRequest;
use App\Models\SiteResetSetting;
use App\Services\MemberCredentialService;
use App\Services\NodeAccess;
use App\Subscriptions\SubscriptionFormat;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class MemberSubscriptionController extends Controller
{
    public function show(Request $request, NodeAccess $access): Response
    {
        abort_unless($request->isSecure(), 400);

        return DB::transaction(function () use ($request, $access): Response {
            $member = $request->user()->load(['assignment.plan', 'credential']);
            $assignment = $member->assignment;
            $credential = $member->credential;
            $quotaBytes = $assignment?->quotaBytes();
            $nodes = $credential ? $access->nodes($credential) : new Collection();
            $protocols = $nodes->map(fn ($node) => NodeProtocol::tryFrom((string) $node->getRawOriginal('protocol')))->all();
            $supported = ! in_array(null, $protocols, true);
            $available = $nodes->isNotEmpty() && $supported;
            [$status, $description] = match (true) {
                ! $assignment => ['未分配套餐', '请联系管理员分配套餐，之后即可获取订阅。'],
                (bool) $assignment->revoked_at => ['分配已撤销', '订阅下载已暂停，请联系管理员重新分配。'],
                $assignment->expires_at?->lte(now()) => ['分配已到期', '订阅下载已暂停，请联系管理员延期。'],
                $quotaBytes !== null && $assignment->upload_bytes >= $quotaBytes - $assignment->download_bytes
                    => ['额度已用尽', '订阅下载已暂停，请等待用量重置或联系管理员调整套餐。'],
                ! $credential => ['访问凭证尚未准备', '请联系管理员生成访问凭证；刷新页面不会自动生成。'],
                $nodes->isEmpty() => ['暂无可用节点', '当前没有共同启用访问组内的启用节点，请联系管理员。'],
                ! $supported => ['节点版本暂不支持', '当前授权节点的版本不受支持，请联系管理员检查；暂不提供订阅下载。'],
                default => ['订阅可用', '选择与你的客户端相符的格式，复制订阅链接或下载完整配置。'],
            };
            $formats = SubscriptionFormat::cases();
            $links = [];
            $qxNodesLink = null;
            if ($available) {
                $token = $credential->subscription_token;
                foreach ($formats as $format) {
                    if (array_any($protocols, $format->supports(...))) {
                        $links[$format->value] = route('subscriptions.export', ['format' => $format->value, 'token' => $token]);
                    }
                }
                if (isset($links[SubscriptionFormat::QuantumultX->value])) {
                    $qxNodesLink = route('subscriptions.qx.nodes', ['token' => $token]);
                }
            }

            $businessTimezone = SiteResetSetting::findOrFail(1)->business_timezone;

            return response()->view('subscriptions.show', compact('credential', 'nodes', 'available', 'status', 'description', 'formats', 'links', 'qxNodesLink', 'businessTimezone'))
                ->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer')
                ->header('X-Content-Type-Options', 'nosniff');
        });
    }

    public function rotate(RotateMemberCredentialRequest $request, MemberCredentialService $credentials): RedirectResponse
    {
        abort_unless($request->isSecure(), 400);
        $member = $request->user();
        $credentials->rotate($member, $member, (int) $request->validated('subscription_version'), (int) $request->validated('connection_version'));

        return redirect()->route('subscription.show')->with('status', '订阅令牌和连接凭证已重置。旧链接立即失效，请使用新链接重新导入订阅。节点同步后撤销旧连接身份，通信故障会延迟生效。');
    }
}
