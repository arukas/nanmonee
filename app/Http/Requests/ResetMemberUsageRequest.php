<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResetMemberUsageRequest extends FormRequest
{
    public function rules(): array
    {
        return ['confirm_reset' => ['required', 'accepted']];
    }

    public function messages(): array
    {
        return ['confirm_reset.*' => '请先确认清零该成员的当前上传和下载用量。'];
    }
}
