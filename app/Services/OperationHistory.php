<?php

namespace App\Services;

use App\Models\SiteResetSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

class OperationHistory
{
    public const array SOURCES = [
        'account' => ['user_operations', 'user_id', '账号'],
        'assignment' => ['member_assignment_operations', 'assignment_id', '个人分配'],
        'credential' => ['member_credential_operations', 'credential_id', '成员凭证'],
        'plan' => ['plan_operations', 'plan_id', '套餐模板'],
        'group' => ['access_group_operations', 'access_group_id', '访问组'],
        'node' => ['node_operations', 'node_id', '节点'],
        'certificate' => ['certificate_operations', 'certificate_id', '证书'],
        'vps' => ['vps_operations', 'vps_id', 'VPS'],
        'setting' => ['site_reset_setting_operations', 'setting_id', '站点设置'],
        'outbound' => ['site_outbound_setting_operations', 'setting_id', '全局出站规则'],
        'announcement' => ['announcement_operations', 'announcement_id', '公告'],
        'telegram' => ['telegram_setting_operations', 'setting_id', 'Telegram 设置'],
    ];

    public const array ACTIONS = [
        'created' => '创建', 'assigned' => '首次分配', 'reassigned' => '重新分配', 'updated' => '修改',
        'enabled' => '启用', 'disabled' => '停用', 'revoked' => '撤销分配',
        'usage_reset' => '手动重置用量', 'auto_reset' => '自动重置用量', 'plan_switched_reset' => '更换套餐并重置用量',
        'connection_rotated' => '轮换连接身份', 'subscription_rotated' => '轮换订阅令牌',
        'credentials_reset' => '重置订阅及连接凭证',
        'obfs_rotated' => '轮换 Salamander 密码',
        'api_key_created' => '生成节点密钥', 'api_key_rotated' => '轮换节点密钥',
        'password_reset' => '管理员重置密码', 'password_changed' => '本人修改密码',
        'admin_created' => '本地创建管理员', 'admin_recovered' => '本地恢复管理员',
        'published' => '发布', 'unpublished' => '撤回',
        'imported' => '导入 Bot 配置', 'token_replaced' => '更换 Bot Token',
        'webhook_registered' => '注册 Webhook', 'webhook_deleted' => '删除 Webhook',
        'probe_issued' => '生成 VPS 探针',
        'unlock_check_requested' => '请求 VPS 解锁检测',
        'address_synced' => '自动同步公网地址',
        'upgrade_requested' => '提交 Agent 升级', 'upgrade_cancelled' => '撤销 Agent 升级',
        'updater_issued' => '生成升级器安装脚本',
        'deleted' => '删除证书', 'renewal_queued' => '加入证书续期队列',
    ];

    public const array TASKS = [
        'usage:reset-due' => '自动周期重置', 'horizon:snapshot' => 'Horizon 指标快照',
        'telegram:scan' => 'Telegram 发送补扫', 'telegram:daily-report' => 'Telegram 每日用量',
        'telegram:quota-alerts' => 'Telegram 流量预警',
        'telegram:expiry-reminders' => 'Telegram 到期提醒',
        'vps:refresh-network' => 'VPS 公开网络查询',
        'certificates:renew-due' => '证书自动续期',
        'rules:sync-mihomo' => 'Mihomo 规则集同步',
    ];

    private const array FIELDS = [
        'account' => ['is_admin', 'is_active', 'must_change_password', 'auth_version'],
        'assignment' => ['user_id', 'plan_id', 'plan_name', 'quota_bytes', 'reset_mode', 'five_hour_quota_bytes', 'five_hour_started_at', 'five_hour_used_bytes', 'upload_bytes', 'download_bytes', 'assigned_at', 'expires_at', 'revoked_at', 'next_reset_at', 'last_reset_period', 'access_group_ids'],
        'credential' => ['user_id', 'connection_version', 'subscription_version', 'connection_rotated_at', 'subscription_rotated_at'],
        'plan' => ['name', 'quota_gib', 'five_hour_quota_gib', 'reset_mode', 'is_active', 'access_group_ids'],
        'group' => ['name', 'is_active'],
        'node' => ['vps_id', 'name', 'protocol', 'port', 'connect_address', 'connect_port', 'hysteria2_ports', 'hysteria2_obfs_type', 'hysteria2_up_mbps', 'hysteria2_down_mbps', 'warp_summary', 'server_name', 'handshake_address', 'handshake_port', 'certificate_id', 'tls_certificate_path', 'tls_private_key_path', 'sort_order', 'is_active', 'access_group_ids', 'api_key_version', 'api_key_rotated_at', 'outbound_rules'],
        'certificate' => ['name', 'source', 'domains', 'status', 'expires_at', 'revision', 'cloudflare_zone_id'],
        'vps' => [
            'name', 'country_code', 'public_address', 'auto_sync_public_address', 'notes', 'is_active', 'telecom_route', 'unicom_route', 'mobile_route', 'ingress_mbps', 'egress_mbps', 'node_release_id', 'upgrade_request_id',
            'upgrade_requested_at', 'upgrade_requested_by', 'upgrade_completed_at',
            'upgrade_outcome', 'updater_token_issued_at', 'updater_version',
            'unlock_check_requested_at',
        ],
        'setting' => ['default_reset_mode', 'business_timezone', 'subscription_domains', 'prefer_subscription_domain'],
        'outbound' => ['outbound_rules'],
        'announcement' => ['title', 'is_published', 'published_at'],
        'telegram' => ['bot_id', 'bot_username', 'bot_name', 'is_enabled', 'daily_report_time', 'webhook_url', 'announcement_chat_id', 'announcement_chat_title', 'announcement_chat_type', 'version', 'verified_at'],
    ];

    public const array LABELS = [
        'is_admin' => '管理员', 'is_active' => '启用', 'must_change_password' => '下次必须改密', 'auth_version' => '会话版本',
        'user_id' => '成员编号', 'plan_id' => '套餐编号', 'plan_name' => '套餐名称', 'quota_bytes' => '额度（字节；空值为不限）',
        'five_hour_quota_gib' => '5 小时额度（GiB）',
        'five_hour_quota_bytes' => '5 小时额度（字节）',
        'five_hour_started_at' => '5 小时窗口开始时间',
        'five_hour_used_bytes' => '5 小时已用（字节）',
        'quota_gib' => '额度（GiB；空值为不限）',
        'reset_mode' => '重置方式', 'upload_bytes' => '上传（字节）', 'download_bytes' => '下载（字节）',
        'assigned_at' => '分配时间', 'expires_at' => '到期时间', 'revoked_at' => '撤销时间', 'next_reset_at' => '下次重置时间',
        'last_reset_period' => '已重置周期', 'access_group_ids' => '访问组编号', 'name' => '名称',
        'connection_version' => '连接身份版本', 'subscription_version' => '订阅令牌版本',
        'connection_rotated_at' => '连接身份更新时间', 'subscription_rotated_at' => '订阅令牌更新时间',
        'port' => '端口', 'server_name' => 'TLS 名称',
        'vps_id' => 'VPS 编号', 'protocol' => '节点协议', 'connect_address' => '连接地址覆盖', 'public_address' => '公网地址', 'auto_sync_public_address' => '自动跟随公网 IP', 'notes' => '备注',
        'handshake_address' => '握手地址', 'handshake_port' => '握手端口', 'sort_order' => '排序',
        'certificate_id' => '面板证书', 'domains' => '证书域名', 'source' => '证书来源', 'status' => '状态', 'revision' => '证书版本', 'cloudflare_zone_id' => 'Cloudflare Zone ID',
        'tls_certificate_path' => '证书文件路径', 'tls_private_key_path' => '私钥文件路径',
        'api_key_version' => '节点密钥版本', 'api_key_rotated_at' => '节点密钥更新时间',
        'outbound_rules' => '出站规则',
        'telecom_route' => '电信线路', 'unicom_route' => '联通线路', 'mobile_route' => '移动线路',
        'country_code' => '订阅地区', 'ingress_mbps' => '整机入站（Mbps）', 'egress_mbps' => '整机出站（Mbps）',
        'connect_port' => '公网连接端口',
        'hysteria2_obfs_type' => 'Hysteria2 混淆类型',
        'hysteria2_ports' => 'Hysteria2 端口跳跃范围',
        'hysteria2_up_mbps' => 'Hysteria2 上行带宽（Mbps）',
        'hysteria2_down_mbps' => 'Hysteria2 下行带宽（Mbps）',
        'warp_summary' => 'WARP 内置出站配置',
        'default_reset_mode' => '默认重置方式', 'business_timezone' => '业务时区',
        'subscription_domains' => '备用订阅域名', 'prefer_subscription_domain' => '优先使用备用域名',
        'node_release_id' => '目标版本', 'upgrade_request_id' => '升级请求', 'upgrade_requested_at' => '请求时间',
        'upgrade_requested_by' => '请求人', 'upgrade_completed_at' => '完成时间', 'upgrade_outcome' => '升级结果',
        'updater_token_issued_at' => '升级器令牌签发时间', 'updater_version' => '升级器版本',
        'unlock_check_requested_at' => '请求解锁检测时间',
        'title' => '标题', 'is_published' => '已发布', 'published_at' => '发布时间',
        'bot_id' => 'Bot 编号', 'bot_username' => 'Bot 用户名', 'bot_name' => 'Bot 名称',
        'daily_report_time' => '日报时间', 'webhook_url' => 'Webhook 地址',
        'announcement_chat_id' => '公告目标编号', 'announcement_chat_title' => '公告目标名称',
        'announcement_chat_type' => '公告目标类型', 'version' => '配置版本', 'verified_at' => '核验时间',
    ];

    public function operations(): Builder
    {
        $union = null;
        foreach (self::SOURCES as $type => [$table, $key]) {
            $query = DB::table($table)->select('id', $key.' as object_id', 'actor_id', 'created_at', 'values_before', 'values_after')
                ->selectRaw('? as type', [$type]);
            $type === 'setting' ? $query->selectRaw("'updated' as action") : $query->addSelect('action');
            $union = $union ? $union->unionAll($query) : $query;
        }

        return DB::query()->fromSub($union, 'records')->leftJoin('users as actors', 'actors.id', '=', 'records.actor_id')
            ->select('records.*', 'actors.username as actor_username');
    }

    public function failures(): Builder
    {
        // Never read job payloads, exception messages or arbitrary connection/queue names into the page.
        $jobs = DB::table('failed_jobs')->select('id', 'failed_at as created_at')->selectRaw("'queue' as type, 'queue' as task");
        $tasks = DB::table('scheduled_task_failures')->select('id', 'created_at')->selectRaw("'schedule' as type")->addSelect('task');

        return DB::query()->fromSub($jobs->unionAll($tasks), 'records');
    }

    public function changes(object $record): array
    {
        $before = json_decode($record->values_before ?? 'null', true) ?? [];
        $after = json_decode($record->values_after, true) ?? [];
        $changes = [];
        // Only the documented public fields may leave an operation record, including legacy records.
        foreach (self::FIELDS[$record->type] as $field) {
            if (array_key_exists($field, $after) && (! array_key_exists($field, $before) || $after[$field] !== $before[$field])) {
                $changes[self::LABELS[$field]] = [
                    array_key_exists($field, $before) ? json_encode($before[$field], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '未设置',
                    json_encode($after[$field], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ];
            }
        }

        return $changes;
    }

    public function browse(array $filters, bool $failures): array
    {
        if (! $failures && ! empty($filters['object_id']) && empty($filters['type'])) {
            throw ValidationException::withMessages(['type' => '按对象编号查询时，请同时选择对象类型。'])->redirectTo(route('operations.index'));
        }
        $timezone = SiteResetSetting::findOrFail(1)->business_timezone;
        $query = $failures ? $this->failures() : $this->operations();
        $query->when($filters['type'] ?? null, fn ($query, $type) => $query->where('records.type', $type));
        if (! $failures) {
            $query->when($filters['object_id'] ?? null, fn ($query, $id) => $query->where('records.object_id', $id))
                ->when($filters['action'] ?? null, fn ($query, $action) => $query->where('records.action', $action));
        }
        if (! empty($filters['start'])) {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', $filters['start'], $timezone)->utc();
            $end = CarbonImmutable::createFromFormat('!Y-m-d', $filters['end'], $timezone)->addDay()->utc();
            $query->where('records.created_at', '>=', $start)->where('records.created_at', '<', $end);
        }
        $records = $query->orderByDesc('records.created_at')->orderBy('records.type')->orderByDesc('records.id')
            ->paginate(15, ['*'], 'page', isset($filters['page']) ? (int) $filters['page'] : null)->appends($filters);
        if (! $failures) {
            $records->through(function ($record) {
                $record->changes = $this->changes($record);
                unset($record->values_before, $record->values_after);

                return $record;
            });
        }

        return compact('records', 'filters', 'failures', 'timezone');
    }

    public function subscriptionRequests(array $filters, ?int $page = null): array
    {
        $member = $filters['member'] ?? null;
        $records = DB::table('subscription_request_logs as logs')->leftJoin('users', 'users.id', '=', 'logs.user_id')
            ->when($member !== null, fn ($query) => $query->where('logs.user_id', $member))
            ->select('logs.*', 'users.username')->orderByDesc('logs.id')->paginate(25, ['*'], 'page', $page)->appends($filters);
        $timezone = SiteResetSetting::findOrFail(1)->business_timezone;

        return compact('records', 'member', 'timezone');
    }
}
