<?php

namespace App\Http\Requests;

use App\Models\SiteResetSetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveMemberAssignmentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'plan_id' => ['bail', 'required', 'integer', Rule::exists('plans', 'id')],
            'expires_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'business_timezone' => ['required', Rule::in([SiteResetSetting::findOrFail(1)->business_timezone])],
            'usage_handling' => ['nullable', 'string', Rule::in(['keep', 'reset'])],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->filled('expires_at') && ! $validator->errors()->hasAny(['expires_at', 'business_timezone'])) {
                $expiry = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $this->input('expires_at'), $this->input('business_timezone'));

                if ($expiry->format('Y-m-d\TH:i') !== $this->input('expires_at')) {
                    $validator->errors()->add('expires_at', '该时间在业务时区不存在，请选择有效时间。');
                }
            }
        }];
    }

    public function messages(): array
    {
        return [
            'plan_id.*' => '请选择有效的套餐。',
            'expires_at.*' => '请选择有效的到期时间，或留空表示长期有效。',
            'business_timezone.*' => '站点业务时区已变更，请刷新页面后重新填写到期时间。',
            'usage_handling.*' => '请选择有效的当前计费周期流量处理方式。',
        ];
    }
}
