<?php

namespace App\Mcp;

use App\Models\AdminMcpToken;
use App\Models\NodeRelease;
use App\Models\Vps;
use App\Services\NodeReleaseManagement;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use RuntimeException;

class ReleaseTools
{
    public function __construct(private NodeReleaseManagement $releases)
    {
    }

    public function tools(): array
    {
        $id = fn (JsonSchema $schema): array => ['node_release_id' => $schema->integer()->min(1)->required()];
        $page = fn (JsonSchema $schema): array => ['page' => $schema->integer()->min(1)->max(100000)];
        $ops = [AdminMcpToken::MANAGE, AdminMcpToken::OPERATIONS];

        return [
            new AdminTool('node_releases_list', '按状态分页查看已登记版本、下载来源和引用数量。', $this->listing(...), fn (JsonSchema $schema): array => [
                ...$page($schema), 'status' => $schema->string()->enum(['active', 'inactive', 'all']),
            ]),
            new AdminTool('node_release_get', '查看指定版本的下载信息、摘要和引用 VPS。', $this->show(...), fn (JsonSchema $schema): array => [
                ...$id($schema), ...$page($schema),
            ], targetArgument: 'node_release_id', authorize: $this->target(...)),
            new AdminTool('node_release_create', '登记节点发布版本和三个 SHA-256 校验值。', $this->create(...), $this->fields(...), $ops),
            new AdminTool('node_release_update', '修改已登记版本的下载来源、版本号、备注和摘要。', $this->update(...), fn (JsonSchema $schema): array => [
                ...$id($schema), ...$this->fields($schema),
            ], $ops, 'node_release_id', $this->target(...)),
            new AdminTool('node_release_retire', '停用未被 VPS 引用的版本。', $this->retire(...), $id, $ops, 'node_release_id', $this->target(...)),
            new AdminTool('node_release_sync', '从配置的 GitHub 项目导入缺失版本，返回新增、已有和跳过的数量。', $this->sync(...), scopes: $ops, external: true),
        ];
    }

    private function fields(JsonSchema $schema): array
    {
        return [
            'version' => $schema->string()->max(32)->required()->description('点分版本号，可带预发布后缀。'),
            'download_base' => $schema->string()->max(255)->nullable()->description('产物 HTTPS 目录，留空使用已配置的 GitHub Release。'),
            'node_sha256' => $schema->string()->min(64)->max(64)->required(),
            'updater_sha256' => $schema->string()->min(64)->max(64)->required(),
            'nodectl_sha256' => $schema->string()->min(64)->max(64)->required(),
            'notes' => $schema->string()->max(500)->nullable(),
        ];
    }

    private function listing(Request $request): array
    {
        Gate::authorize('viewAny', Vps::class);
        $data = $request->validate(['status' => 'sometimes|in:active,inactive,all', 'page' => 'sometimes|integer:strict|min:1|max:100000']);
        $status = $data['status'] ?? 'all';
        $page = $this->releases->listing()
            ->when($status !== 'all', fn ($query) => $query->where('is_active', $status === 'active'))
            ->simplePaginate(15, ['*'], 'page', $data['page'] ?? 1);

        return [
            'rows' => $page->map(fn (NodeRelease $release): array => [...$this->summary($release), 'vps_count' => $release->vps_count])->all(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ];
    }

    private function target(Request $request): NodeRelease
    {
        Gate::authorize('viewAny', Vps::class);
        $input = $request->validate(['node_release_id' => 'required|integer:strict|min:1']);

        return NodeRelease::findOrFail($input['node_release_id']);
    }

    private function summary(NodeRelease $release): array
    {
        $url = parse_url($release->download_base);
        $plain = is_array($url) && array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($url)) === [];

        return [
            ...$release->only(['id', 'version', 'node_sha256', 'updater_sha256', 'nodectl_sha256', 'notes', 'is_active']),
            'download_base' => $plain ? $release->download_base : null,
        ];
    }

    private function show(Request $request, NodeRelease $release): array
    {
        $input = $request->validate(['page' => 'sometimes|integer:strict|min:1|max:100000']);
        $page = $release->vps()->orderBy('id')->simplePaginate(15, ['id', 'name', 'is_active'], 'page', $input['page'] ?? 1);

        return [
            ...$this->summary($release),
            'vps' => $page->map(fn (Vps $vps): array => $vps->only(['id', 'name', 'is_active']))->all(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ];
    }

    private function create(Request $request): array
    {
        Gate::authorize('viewAny', Vps::class);

        return ['node_release_id' => $this->releases->save(new NodeRelease(), $request->all())->id];
    }

    private function update(Request $request, NodeRelease $release): array
    {
        return ['node_release_id' => $this->releases->save($release, $request->all())->id];
    }

    private function retire(Request $request, NodeRelease $release): array
    {
        $this->releases->retire($release);

        return ['node_release_id' => $release->id, 'is_active' => $release->is_active];
    }

    private function sync(): array
    {
        Gate::authorize('viewAny', Vps::class);
        try {
            $result = $this->releases->sync();
        } catch (RuntimeException) {
            throw new AdminMcpOperationException('not_ready');
        }
        if ($result === false) {
            throw new AdminMcpOperationException('rate_limited', ['retry_after_seconds' => $this->releases->syncRetryAfter()]);
        }

        return [
            'imported_count' => count($result['imported']),
            'existing_count' => count($result['existing']),
            'skipped_count' => count($result['skipped']),
        ];
    }
}
