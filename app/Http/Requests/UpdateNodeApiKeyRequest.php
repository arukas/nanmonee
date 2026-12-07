<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateNodeApiKeyRequest extends FormRequest
{
    public function rules(): array
    {
        return ['confirm_rotation' => ['required', 'accepted'], 'version' => ['required', 'integer', 'between:0,2147483646']];
    }

    public function messages(): array
    {
        return ['confirm_rotation.*' => '请确认本次节点密钥变更的影响。', 'version.*' => '节点密钥版本无效，请刷新页面后重新确认。'];
    }
}
