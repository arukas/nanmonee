<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RotateMemberCredentialRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'confirm_rotation' => ['required', 'accepted'],
            'subscription_version' => ['required', 'integer', 'min:1', 'max:2147483646'],
            'connection_version' => ['required', 'integer', 'min:1', 'max:2147483646'],
        ];
    }

    public function messages(): array
    {
        return [
            'confirm_rotation.*' => '请先确认本次轮换的影响。',
            'subscription_version.*' => '订阅令牌版本无效，请刷新页面后重新确认。',
            'connection_version.*' => '连接凭证版本无效，请刷新页面后重新确认。',
        ];
    }
}
