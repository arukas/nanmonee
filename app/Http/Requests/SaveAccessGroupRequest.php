<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SaveAccessGroupRequest extends FormRequest
{
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:100']];
    }

    public function messages(): array
    {
        return [
            'name.required' => '请填写访问组名称。',
            'name.string' => '访问组名称必须是文字。',
            'name.max' => '访问组名称不能超过 100 个字符。',
        ];
    }
}
