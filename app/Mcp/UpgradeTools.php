<?php

namespace App\Mcp;

use App\Models\AdminMcpToken;
use App\Models\Vps;
use App\Services\VpsUpgradeManagement;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

class UpgradeTools
{
    public function __construct(private VpsUpgradeManagement $management, private AdminMcpAttachments $attachments)
    {
    }

    public function tools(): array
    {
        $vpsId = fn (JsonSchema $schema): array => ['vps_id' => $schema->integer()->min(1)->required()];
        $view = AdminTool::model(Vps::class, 'vps_id', 'view');
        $update = AdminTool::model(Vps::class, 'vps_id', 'update');
        $ops = [AdminMcpToken::MANAGE, AdminMcpToken::OPERATIONS];

        return [
            new AdminTool('vps_upgrade_get', '按升级请求号查询受理、回报、撤销或替换状态。省略请求号时读取当前目标。', $this->status(...), fn (JsonSchema $schema): array => [
                ...$vpsId($schema), 'upgrade_request_id' => $schema->string()->format('uuid'),
            ], targetArgument: 'vps_id', authorize: $view),
            new AdminTool('vps_upgrade_request', '为 VPS 登记升级目标并返回请求号。用 vps_upgrade_get 按此号观察最终回报。', $this->request(...), fn (JsonSchema $schema): array => [
                ...$vpsId($schema), 'node_release_id' => $schema->integer()->min(1)->required(),
            ], $ops, 'vps_id', $update),
            new AdminTool('vps_upgrade_cancel', '撤销仍待执行且与请求号一致的 VPS 升级。', $this->cancel(...), fn (JsonSchema $schema): array => [
                ...$vpsId($schema), 'upgrade_request_id' => $schema->string()->format('uuid')->required(),
            ], $ops, 'vps_id', $update),
            new AdminTool('vps_updater_script', '轮换 VPS 升级器令牌并签发短期安装脚本附件。', $this->script(...), $vpsId, [...$ops, AdminMcpToken::SENSITIVE], 'vps_id', $update),
        ];
    }

    private function status(Request $request, Vps $vps): array
    {
        $input = $request->validate(['upgrade_request_id' => 'sometimes|required|uuid']);

        return $this->management->status($vps, isset($input['upgrade_request_id']) ? strtolower($input['upgrade_request_id']) : null);
    }

    private function request(Request $request, Vps $vps): array
    {
        $id = $this->management->request($request->user(), $vps, $request->get('node_release_id'));
        if ($id === false) {
            throw new AdminMcpOperationException('rate_limited', ['retry_after_seconds' => $this->management->retryAfter($vps)]);
        }

        return ['vps_id' => $vps->id, 'node_release_id' => $vps->node_release_id, 'upgrade_request_id' => $id, 'status' => 'accepted'];
    }

    private function cancel(Request $request, Vps $vps): array
    {
        $input = $request->validate(['upgrade_request_id' => 'required|uuid']);
        $id = strtolower($input['upgrade_request_id']);
        $this->management->cancel($request->user(), $vps, $id);

        return ['vps_id' => $vps->id, 'upgrade_request_id' => $id, 'status' => 'cancelled'];
    }

    private function script(Request $request, Vps $vps, string $callId): array
    {
        abort_unless(request()->isSecure(), 403);
        $content = $this->management->issueUpdater($request->user(), $vps);

        return ['vps_id' => $vps->id, 'attachment' => $this->attachments->issue(
            $callId,
            'vps-'.$vps->id.'-updater-install.sh',
            'text/x-shellscript',
            $content,
            $vps,
            [AdminMcpToken::MANAGE, AdminMcpToken::OPERATIONS],
        )];
    }
}
