<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class StoreMemberRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'regex:/\A[a-z0-9][a-z0-9_.-]{2,31}\z/', 'unique:users,username'],
            'name' => ['required', 'string', 'max:50'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ];
    }
}
