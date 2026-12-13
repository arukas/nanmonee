<?php

namespace App\Http\Requests;

use App\Enums\ResetMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SavePlanRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        // Without JavaScript the browser submits both sets of controls.
        if ($this->routeIs('plans.store', 'plans.update') && $this->has('traditional_unlimited')) {
            $weekly = $this->input('reset_mode') === ResetMode::WeeklyMonday->value;
            $this->merge([
                'quota_unlimited' => $weekly ? false : $this->input('traditional_unlimited'),
                'five_hour_quota_gib' => $weekly ? $this->input('five_hour_quota_gib') : null,
            ]);
        }
    }

    public function rules(): array
    {
        $weekly = $this->input('reset_mode') === ResetMode::WeeklyMonday->value;

        return [
            'name' => ['required', 'string', 'max:100'],
            'quota_unlimited' => $weekly ? ['required', 'boolean', 'declined'] : ['required', 'boolean'],
            'five_hour_quota_gib' => ['bail', Rule::prohibitedIf(! $weekly), 'nullable', 'numeric', 'integer', 'min:1', 'max:2147483647'],
            'quota_gib' => [Rule::excludeIf(fn () => ! $weekly && $this->boolean('quota_unlimited')), 'bail', 'required', 'numeric', 'integer', $weekly ? 'min:1' : 'min:0', 'max:2147483647'],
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
            'quota_unlimited.declined' => '周期限额必须设置每周额度。',
            'five_hour_quota_gib.prohibited' => '传统套餐不能设置 5 小时额度。',
            'five_hour_quota_gib.*' => '5 小时额度请留空或填写 1–2147483647 GiB 的整数。',
            'quota_unlimited.*' => '请选择有效的额度限制。',
            'quota_gib.required' => '请填写套餐额度。',
            'quota_gib.numeric' => '套餐额度须为整数 GiB。',
            'quota_gib.integer' => '套餐额度须为整数 GiB。',
            'quota_gib.min' => '套餐额度不能小于 :min GiB。',
            'quota_gib.max' => '默认额度不能超过 2147483647 GiB。',
            'reset_mode.required' => '请选择重置方式。',
            'reset_mode.enum' => '请选择有效的重置方式。',
            'access_group_ids.array' => '请使用列表选择访问组。',
            'access_group_ids.*' => '请选择有效且不重复的访问组。',
        ];
    }
}
