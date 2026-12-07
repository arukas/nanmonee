<?php

namespace App\Mcp;

use App\Http\Requests\ResetMemberPasswordRequest;
use App\Http\Requests\RotateMemberCredentialRequest;
use App\Http\Requests\StoreMemberRequest;
use App\Http\Requests\UpdateMemberStatusRequest;
use App\Models\AdminMcpToken;
use App\Models\User;
use App\Services\MemberCredentialService;
use App\Services\MemberManagement;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

class MemberTools
{
    public function __construct(private MemberManagement $members, private MemberCredentialService $credentials)
    {
    }

    public function tools(): array
    {
        $manage = [AdminMcpToken::MANAGE];

        return [
            new AdminTool('members_list', '按用户名或名称分页查找普通成员。', $this->list(...), fn (JsonSchema $schema): array => [
                'q' => $schema->string()->max(50),
                'page' => $schema->integer()->min(1),
            ]),
            $this->memberTool('member_get', '按 ID 查看普通成员详情。', fn (Request $request, User $member): array => $this->summary($member)),
            new AdminTool('member_create', '配发普通成员账号并准备访问凭证。', $this->create(...), fn (JsonSchema $schema): array => [
                'username' => $schema->string()->min(3)->max(32)->required(),
                'name' => $schema->string()->max(50)->required(),
                ...$this->passwordFields($schema),
            ], $manage),
            $this->memberTool(
                'member_status_set',
                '启用或停用成员，并立即使已有网页登录失效。',
                $this->status(...),
                fn (JsonSchema $schema): array => ['is_active' => $schema->boolean()->required()],
                $manage
            ),
            $this->memberTool(
                'member_password_reset',
                '配发新的成员初始密码，并立即使已有网页登录失效。',
                $this->resetPassword(...),
                $this->passwordFields(...),
                $manage
            ),
            $this->memberTool(
                'member_credential_get',
                '查看访问凭证是否就绪、凭证版本与轮换日期。',
                fn (Request $request, User $member): array => $this->credentialSummary($member)
            ),
            $this->memberTool('member_credential_create', '为旧成员补建凭证，重复请求复用已有凭证。', $this->createCredential(...), scopes: $manage),
            $this->memberTool(
                'member_credential_rotate',
                '一起轮换订阅令牌与连接凭证。旧订阅链接立即失效。',
                $this->rotate(...),
                fn (JsonSchema $schema): array => [
                    'subscription_version' => $schema->integer()->min(1)->max(2147483646)->required(),
                    'connection_version' => $schema->integer()->min(1)->max(2147483646)->required(),
                    'confirm_rotation' => $schema->boolean()->required(),
                ],
                $manage
            ),
            $this->memberTool(
                'member_credential_token_export',
                '签发包含现有订阅令牌的短期附件。凭同一 Token 取件。',
                $this->export(...),
                scopes: [AdminMcpToken::SENSITIVE],
                throttle: 10
            ),
        ];
    }

    public static function member(Request $request): User
    {
        $data = $request->validate(['member_id' => ['required', 'integer:strict', 'min:1']]);
        $member = User::findOrFail($data['member_id']);
        Gate::authorize('update', $member);

        return $member;
    }

    private function memberTool(string $name, string $description, \Closure $action, ?\Closure $input = null, array $scopes = [], ?int $throttle = null): AdminTool
    {
        return new AdminTool($name, $description, $action, fn (JsonSchema $schema): array => [
            'member_id' => $schema->integer()->min(1)->required(),
            ...($input === null ? [] : $input($schema)),
        ], $scopes, 'member_id', self::member(...), $throttle);
    }

    private function list(Request $request): array
    {
        Gate::authorize('viewAny', User::class);
        $data = $request->validate(['q' => MemberManagement::SEARCH_RULES, 'page' => ['sometimes', 'integer:strict', 'min:1', 'max:100000']]);
        $page = $this->members->search($data['q'] ?? '')->simplePaginate(15, ['*'], 'page', $data['page'] ?? 1);

        return [
            'members' => $page->map($this->summary(...))->all(),
            'next_page' => $page->hasMorePages() ? $page->currentPage() + 1 : null,
        ];
    }

    private function summary(User $member): array
    {
        return [
            ...$member->only(['id', 'name', 'username', 'is_active', 'must_change_password']),
            'plan_id' => $member->assignment?->plan_id,
            'created_at' => $member->created_at?->toIso8601String(),
        ];
    }

    private function passwordFields(JsonSchema $schema): array
    {
        return [
            'password' => $schema->string()->min(8)->max(72)->required()->description('至少 8 个字符，不超过 72 字节。'),
            'password_confirmation' => $schema->string()->min(8)->max(72)->required(),
        ];
    }

    private function create(Request $request): array
    {
        Gate::authorize('create', User::class);
        $data = FormRequestValidator::validate(StoreMemberRequest::class, $request->all());
        $member = $this->members->create($request->user(), $data, $this->credentials);

        return ['member_id' => $member->id];
    }

    private function status(Request $request, User $member): array
    {
        $data = FormRequestValidator::validate(UpdateMemberStatusRequest::class, $request->all());
        $this->members->setActive($request->user(), $member, (bool) $data['is_active']);

        return ['member_id' => $member->id, 'is_active' => $member->is_active];
    }

    private function resetPassword(Request $request, User $member): array
    {
        $data = FormRequestValidator::validate(ResetMemberPasswordRequest::class, $request->all());
        $this->members->resetPassword($request->user(), $member, $data['password']);

        return ['member_id' => $member->id, 'must_change_password' => $member->must_change_password];
    }

    private function credentialSummary(User $member): array
    {
        $credential = $member->credential;

        return [
            'member_id' => $member->id,
            'ready' => $credential !== null,
            'subscription_version' => $credential?->subscription_version,
            'connection_version' => $credential?->connection_version,
            'subscription_rotated_at' => $credential?->subscription_rotated_at->toIso8601String(),
            'connection_rotated_at' => $credential?->connection_rotated_at->toIso8601String(),
        ];
    }

    private function createCredential(Request $request, User $member): array
    {
        $this->credentials->create($request->user(), $member);

        return $this->credentialSummary($member);
    }

    private function rotate(Request $request, User $member): array
    {
        $data = FormRequestValidator::validate(RotateMemberCredentialRequest::class, $request->all());
        try {
            $this->credentials->rotate($request->user(), $member, (int) $data['subscription_version'], (int) $data['connection_version']);
        } catch (ValidationException $exception) {
            abort_if(isset($exception->errors()['version']), 409);

            throw $exception;
        }

        return $this->credentialSummary($member);
    }

    private function export(Request $request, User $member, string $callId): array
    {
        abort_unless(request()->isSecure(), 403);
        $credential = $this->credentials->forTokenExport($member);

        return [
            'member_id' => $member->id,
            'subscription_version' => $credential->subscription_version,
            'attachment' => app(AdminMcpAttachments::class)->issue($callId, 'subscription-token.txt', 'text/plain', $credential->subscription_token, $member),
        ];
    }
}
