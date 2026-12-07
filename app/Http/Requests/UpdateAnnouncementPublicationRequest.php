<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAnnouncementPublicationRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'is_published' => ['required', 'boolean'],
            'push_members' => ['nullable', 'boolean'],
            'push_target' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'is_published.*' => '请选择有效的公告发布状态。',
            'push_members.boolean' => '成员推送选项无效。',
            'push_target.boolean' => '群组/频道推送选项无效。',
        ];
    }
}
