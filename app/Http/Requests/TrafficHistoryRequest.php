<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TrafficHistoryRequest extends FormRequest
{
    protected $redirectRoute = 'traffic.history';

    protected $stopOnFirstFailure = true;

    public function rules(): array
    {
        return [
            'range' => ['sometimes', 'required', Rule::in(['recent7', 'recent30', 'month', 'custom'])],
            'month' => ['exclude_unless:range,month', 'required', 'date_format:Y-m'],
            'start' => ['exclude_unless:range,custom', 'required', 'date_format:Y-m-d'],
            'end' => ['exclude_unless:range,custom', 'required', 'date_format:Y-m-d', 'after_or_equal:start'],
            'user_id' => ['bail', Rule::prohibitedIf(! $this->user()->is_admin), 'nullable', 'integer', Rule::exists('users', 'id')->where('is_admin', false)],
            'node_id' => ['bail', Rule::prohibitedIf(! $this->user()->is_admin), 'nullable', 'integer', Rule::exists('nodes', 'id')],
            'daily_page' => ['nullable', 'integer', 'between:1,2147483647'],
            'members_page' => ['nullable', 'integer', 'between:1,2147483647'],
            'nodes_page' => ['nullable', 'integer', 'between:1,2147483647'],
        ];
    }

    public function messages(): array
    {
        return [
            'range.*' => '请选择最近 7 天、最近 30 天、按月或自定日期。',
            'month.*' => '请填写有效月份，格式为 YYYY-MM。',
            'start.*' => '请填写有效的开始日期，格式为 YYYY-MM-DD。',
            'end.*' => '请填写不早于开始日期的有效结束日期。',
            'user_id.*' => '请选择有效成员；普通成员只能查看自己的历史流量。',
            'node_id.*' => '请选择有效节点；节点筛选仅供管理员使用。',
            'daily_page.*' => '请选择有效页码。',
            'members_page.*' => '请选择有效页码。',
            'nodes_page.*' => '请选择有效页码。',
        ];
    }
}
