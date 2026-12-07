<?php

return [
    'required' => '请填写:attribute。',
    'string' => ':attribute必须是文本。',
    'boolean' => ':attribute必须为启用或停用。',
    'confirmed' => '两次输入的:attribute不一致。',
    'current_password' => '当前密码不正确。',
    'different' => ':attribute不能与:other相同。',
    'regex' => ':attribute格式不正确，请使用 3–32 位小写字母、数字、点、下划线或短横线，以字母或数字开头。',
    'unique' => '这个:attribute已经使用，请换一个。',
    'min' => ['string' => ':attribute至少需要 :min 个字符。'],
    'max' => ['string' => ':attribute不能超过 :max 个字符。'],
    'attributes' => [
        'username' => '账号',
        'name' => '显示名称',
        'password' => '密码',
        'current_password' => '当前密码',
        'is_active' => '账号状态',
        'q' => '搜索内容',
    ],
];
