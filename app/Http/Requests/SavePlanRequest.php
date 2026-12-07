<?php

namespace App\Http\Requests;

use App\Enums\ResetMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SavePlanRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'quota_unlimited' => ['required', 'boolean'],
            'quota_gib' => [Rule::excludeIf(fn () => $this->boolean('quota_unlimited')), 'bail', 'required', 'integer', 'min:0', 'max:2147483647'],
            'reset_mode' => ['required', Rule::enum(ResetMode::class)],
            'access_group_ids' => ['nullable', 'array'],
            'access_group_ids.*' => ['bail', 'required', 'integer', 'distinct', Rule::exists('access_groups', 'id')],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => '请填写模板名称。',
            'name.string' => '模板名称必须是文字。',
            'name.max' => '模板名称不能超过 100 个字符。',
            'quota_unlimited.*' => '请选择有效的额度限制。',
            'quota_gib.required' => '请填写默认额度；没有可用流量时填写 0。',
            'quota_gib.integer' => '默认额度须为整数 GiB。',
            'quota_gib.min' => '默认额度不能小于 0 GiB。',
            'quota_gib.max' => '默认额度不能超过 2147483647 GiB。',
            'reset_mode.required' => '请选择重置方式。',
            'reset_mode.enum' => '请选择有效的重置方式。',
            'access_group_ids.array' => '请使用列表选择访问组。',
            'access_group_ids.*' => '请选择有效且不重复的访问组。',
        ];
    }
}
