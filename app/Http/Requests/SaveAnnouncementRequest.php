<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveAnnouncementRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:10000'],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => '请填写公告标题。',
            'title.string' => '公告标题必须是文字。',
            'title.max' => '公告标题不能超过 120 个字符。',
            'body.required' => '请填写公告正文。',
            'body.string' => '公告正文必须是文字。',
            'body.max' => '公告正文不能超过 10000 个字符。',
        ];
    }
}
