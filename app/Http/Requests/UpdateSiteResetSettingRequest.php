<?php

namespace App\Http\Requests;

use App\Enums\ResetMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSiteResetSettingRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'default_reset_mode' => ['required', Rule::enum(ResetMode::class)->except(ResetMode::SiteDefault)],
            'business_timezone' => ['bail', 'required', 'string', 'max:64', 'timezone'],
        ];
    }

    public function messages(): array
    {
        return [
            'default_reset_mode.required' => '请选择站点默认重置方式。',
            'default_reset_mode.enum' => '请选择具体的重置方式，不能再次跟随站点默认。',
            'business_timezone.required' => '请选择业务时区。',
            'business_timezone.string' => '请选择有效的业务时区。',
            'business_timezone.max' => '业务时区名称不能超过 64 个字符。',
            'business_timezone.timezone' => '请选择有效的 IANA 时区，例如 Asia/Singapore 或 UTC。',
        ];
    }
}
