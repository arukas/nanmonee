<?php

namespace App\Http\Requests;

use App\Models\Vps;
use App\Support\CountryCode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveVpsRequest extends FormRequest
{
    private const string HOSTNAME = '/\A(?![0-9.]+\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i';

    protected function prepareForValidation(): void
    {
        if (is_string($country = $this->input('country_code'))) {
            $country = strtoupper(trim($country));
            $this->merge(['country_code' => $country === '' ? null : $country]);
        }
        if (is_string($address = $this->input('public_address'))) {
            $this->merge(['public_address' => filter_var($address, FILTER_VALIDATE_IP) ? inet_ntop(inet_pton($address)) : strtolower($address)]);
        }
        if (is_string($notes = $this->input('notes')) && trim($notes) === '') {
            $this->merge(['notes' => null]);
        }
    }

    public function rules(): array
    {
        $vps = $this->route('vps');
        $unique = ['required', 'string', 'max:253', Rule::anyOf([['ip'], ['regex:'.self::HOSTNAME]])];
        if ($vps instanceof Vps) {
            $unique[] = Rule::unique('vps', 'public_address')->ignore($vps->id);
        } else {
            $unique[] = Rule::unique('vps', 'public_address');
        }

        return [
            'name' => ['required', 'string', 'max:100', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && trim($value) === '') {
                    $fail('请填写 VPS 名称。');
                }
            }],
            'country_code' => ['sometimes', 'nullable', 'string', Rule::in(CountryCode::ALL)],
            'public_address' => ['bail', ...$unique],
            'auto_sync_public_address' => ['sometimes', 'boolean'],
            ...array_fill_keys(array_keys(Vps::CARRIERS), ['nullable', 'string', Rule::in(Vps::routeOptions())]),
            'ingress_mbps' => ['nullable', 'integer', 'between:1,2147483647'],
            'egress_mbps' => ['nullable', 'integer', 'between:1,2147483647'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.*' => '请填写不超过 100 个字符的 VPS 名称。',
            'country_code.*' => '请选择常用地区或输入有效的 ISO 3166-1 两位地区代码。',
            'public_address.*' => '请填写有效的域名、IPv4 或 IPv6 地址，不含协议、端口、路径或尾随点。',
            ...array_fill_keys(array_map(fn ($field) => $field.'.*', array_keys(Vps::CARRIERS)), '请选择列表中的线路。'),
            'ingress_mbps.*' => '入站带宽须为 1 至 2147483647 之间的整数（Mbps）。',
            'egress_mbps.*' => '出站带宽须为 1 至 2147483647 之间的整数（Mbps）。',
            'notes.*' => '备注不能超过 1000 个字符。',
        ];
    }
}
