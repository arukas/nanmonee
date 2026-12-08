<?php

namespace App\Http\Requests;

use App\Enums\NodeProtocol;
use App\Models\Certificate;
use App\NodeApi\OutboundRules;
use App\NodeApi\WarpConfig;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveNodeRequest extends FormRequest
{
    private const string HOSTNAME = '/\A(?![0-9.]+\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i';

    protected function prepareForValidation(): void
    {
        foreach (['connect_address', 'server_name', 'handshake_address'] as $field) {
            if (is_string($value = $this->input($field)) && trim($value) !== '') {
                $this->merge([$field => filter_var($value, FILTER_VALIDATE_IP) ? inet_ntop(inet_pton($value)) : strtolower($value)]);
            }
        }
        if (is_string($value = $this->input('connect_address')) && trim($value) === '') {
            $this->merge(['connect_address' => null]);
        }
        if ($this->input('certificate_id') === '') {
            $this->merge(['certificate_id' => null]);
        }
    }

    public function rules(): array
    {
        $rawProtocol = $this->input('protocol');
        $protocol = is_string($rawProtocol) ? NodeProtocol::tryFrom($rawProtocol) : null;
        $certificateTls = $protocol?->usesCertificateFiles() ?? false;
        $vless = $protocol?->usesReality() ?? false;
        $hysteria2 = $protocol === NodeProtocol::Hysteria2;
        $protocolRules = ['required', Rule::enum(NodeProtocol::class)];
        if ($node = $this->route('node')) {
            $protocolRules[] = Rule::in([$node->getRawOriginal('protocol')]);
        }

        return [
            'name' => ['required', 'string', 'max:100'],
            'protocol' => $protocolRules,
            'port' => ['required', 'integer', 'between:1,65535'],
            'connect_port' => ['nullable', 'integer', 'between:1,65535'],
            'hysteria2_ports' => [
                'bail', Rule::excludeIf(! $hysteria2), 'nullable', 'string', 'max:11', 'regex:/\A[0-9]{1,5}-[0-9]{1,5}\z/D',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value)) {
                        return;
                    }
                    [$start, $end] = array_map(intval(...), explode('-', $value));
                    if ($start < 1 || $end < 1 || $start > 65535 || $end > 65535 || $start > $end) {
                        $fail('Hysteria2 端口跳跃范围须为起始-结束端口，例如 50001-54999；两端须为 1–65535，且起始端口不得大于结束端口。');
                    }
                },
            ],
            'hysteria2_obfs_action' => ['bail', 'nullable', Rule::prohibitedIf(! $hysteria2), Rule::in(['set', 'rotate', 'disable'])],
            'hysteria2_obfs_password' => ['bail', 'nullable', 'required_if:hysteria2_obfs_action,set', 'prohibited_unless:hysteria2_obfs_action,set', 'string', 'min:4', 'max:256', 'regex:/\A[^\p{C}\p{Z},;#]+\z/u'],
            'hysteria2_up_mbps' => ['bail', Rule::excludeIf(! $hysteria2), 'nullable', 'integer', 'between:1,100000'],
            'hysteria2_down_mbps' => ['bail', Rule::excludeIf(! $hysteria2), 'nullable', 'integer', 'between:1,100000'],
            'warp_profile' => ['sometimes', 'nullable', 'string', 'max:'.WarpConfig::MAX_PROFILE_LENGTH],
            'warp_reserved' => ['sometimes', 'nullable', 'string', 'max:64'],
            'warp_mtu' => ['sometimes', 'nullable', 'integer', 'between:576,1500'],
            'warp_workers' => ['sometimes', 'nullable', 'integer', 'between:1,16'],
            'warp_persistent_keepalive' => ['sometimes', 'nullable', 'integer', 'between:0,65535'],
            'warp_ipv6_enabled' => ['sometimes', 'boolean'],
            'warp_clear' => ['sometimes', 'boolean'],
            'connect_address' => ['bail', 'nullable', 'string', 'max:253', Rule::anyOf([['ip'], ['regex:'.self::HOSTNAME]])],
            'server_name' => ['bail', 'required', 'string', 'max:253', 'regex:'.self::HOSTNAME],
            // shortcut: Reject IPv6 handshake literals until the backend stops splitting dest on IPv6 colons.
            'handshake_address' => [Rule::excludeIf(! $vless), 'required', 'string', 'max:253', Rule::anyOf([['ipv4'], ['regex:'.self::HOSTNAME]])],
            'handshake_port' => [Rule::excludeIf(! $vless), 'required', 'integer', 'between:1,65535'],
            'certificate_id' => ['bail', Rule::excludeIf(! $certificateTls), 'nullable', 'integer', 'exists:certificates,id'],
            'tls_certificate_path' => ['bail', Rule::excludeIf(! $certificateTls || $this->filled('certificate_id')), 'required', 'string', 'max:1024', 'regex:~\A/(?:[^\x00-\x1f\x7f/]+/)*[^\x00-\x1f\x7f/]+\z~', 'not_regex:~(^|/)\.{1,2}(/|$)~'],
            'tls_private_key_path' => ['bail', Rule::excludeIf(! $certificateTls || $this->filled('certificate_id')), 'required', 'string', 'max:1024', 'regex:~\A/(?:[^\x00-\x1f\x7f/]+/)*[^\x00-\x1f\x7f/]+\z~', 'not_regex:~(^|/)\.{1,2}(/|$)~'],
            'traffic_multiplier' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'between:0,100'],
            'sort_order' => ['required', 'integer', 'between:0,2147483647'],
            'outbound_rules' => ['sometimes', 'nullable', 'string', 'max:'.OutboundRules::MAX_LENGTH],
            'access_group_ids' => ['nullable', 'array'],
            'access_group_ids.*' => ['bail', 'required', 'integer', 'distinct', Rule::exists('access_groups', 'id')],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $rawProtocol = $this->input('protocol');
            $protocol = is_string($rawProtocol) ? NodeProtocol::tryFrom($rawProtocol) : null;
            $id = $this->input('certificate_id');
            if (! $protocol?->usesCertificateFiles() || $id === null || $id === '' || ! is_scalar($id)) {
                return;
            }
            $certificate = Certificate::find((int) $id);
            if ($certificate === null) {
                return;
            }
            if (! $certificate->usable() || $certificate->expires_at->isPast()) {
                $validator->errors()->add('certificate_id', '所选证书尚未签发或已经过期。');
            } elseif (! is_string($this->input('server_name')) || ! $certificate->covers($this->input('server_name'))) {
                $validator->errors()->add('certificate_id', '所选证书不覆盖当前 TLS SNI；请更换证书或调整 SNI。');
            }
        });
    }

    public function messages(): array
    {
        return [
            'name.*' => '请填写不超过 100 个字符的节点名称。',
            'protocol.*' => '请选择 VLESS、Hysteria2、AnyTLS 或 TUIC；已有节点不能更换协议，请新建节点。',
            'port.*' => '节点端口须为 1–65535 的整数。',
            'connect_port.*' => '连接端口须为 1–65535 的整数。',
            'hysteria2_obfs_password.required_if' => '设置 Salamander 时须填写新密码。',
            'hysteria2_obfs_password.prohibited_unless' => '请先选择“设置指定密码”。',
            'hysteria2_obfs_password.regex' => '密码不能包含空白、控制字符、逗号、分号或井号。',
            'hysteria2_ports.*' => 'Hysteria2 端口跳跃范围须为起始-结束端口，例如 50001-54999；两端须为 1–65535，且起始端口不得大于结束端口。',
            'hysteria2_up_mbps.*' => 'Hysteria2 上行带宽须为 1–100000 之间的整数（Mbps）；留空表示订阅不指定。',
            'hysteria2_down_mbps.*' => 'Hysteria2 下行带宽须为 1–100000 之间的整数（Mbps）；留空表示订阅不指定。',
            'warp_profile.*' => 'wgcf-profile.conf 内容须在 16,384 字符以内。',
            'warp_reserved.*' => 'WARP Reserved 须在 64 字符以内。',
            'warp_mtu.*' => 'WARP MTU 须为 576–1500 的整数（默认 1280）。',
            'warp_workers.*' => 'WARP Workers 须为 1–16 的整数（默认 1）。',
            'warp_persistent_keepalive.*' => 'WARP PersistentKeepalive 须为 0–65535 的整数（0 表示关闭，默认 25）。',
            'connect_address.*' => '连接地址覆盖值须为有效域名或 IP，不含协议、端口或路径；留空表示继承 VPS 公网地址。',
            'server_name.*' => 'SNI 须为有效域名，不含协议、端口或路径。',
            'handshake_address.*' => '握手目标须为有效域名或 IPv4 地址，不含协议、端口或路径。',
            'handshake_port.*' => '握手端口须为 1–65535 的整数。',
            'certificate_id.*' => '请选择有效且覆盖当前 SNI 的面板证书。',
            'tls_certificate_path.*' => '请填写节点服务器上证书文件的绝对路径，不含控制字符。',
            'tls_private_key_path.*' => '请填写节点服务器上私钥文件的绝对路径，不含控制字符。',
            'traffic_multiplier.*' => '流量倍率须为 0–100 之间的数值，最多两位小数。',
            'sort_order.*' => '排序须为 0–2147483647 的整数。',
            'access_group_ids.array' => '请使用列表选择访问组。',
            'access_group_ids.*' => '请选择有效且不重复的访问组。',
        ];
    }
}
