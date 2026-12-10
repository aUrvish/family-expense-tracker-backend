<?php

return [
    'accepted' => '必须接受 :attribute。',
    'array' => ':attribute 必须是一个数组。',
    'between' => [
        'numeric' => ':attribute 必须在 :min 到 :max 之间。',
        'string' => ':attribute 必须在 :min 到 :max 个字符之间。',
    ],
    'boolean' => ':attribute 必须为布尔值。',
    'confirmed' => ':attribute 两次输入不一致。',
    'date' => ':attribute 不是有效的日期。',
    'email' => ':attribute 必须是有效的电子邮件地址。',
    'exists' => '所选的 :attribute 无效。',
    'gt' => [
        'numeric' => ':attribute 必须大于 :value。',
    ],
    'in' => '所选的 :attribute 无效。',
    'integer' => ':attribute 必须是整数。',
    'max' => [
        'numeric' => ':attribute 不能大于 :max。',
        'string' => ':attribute 不能超过 :max 个字符。',
    ],
    'min' => [
        'numeric' => ':attribute 不能小于 :min。',
        'string' => ':attribute 至少需要 :min 个字符。',
    ],
    'numeric' => ':attribute 必须是数字。',
    'prohibits' => '当 :other 存在时，不允许填写 :attribute。',
    'required' => ':attribute 不能为空。',
    'required_without' => '当 :values 不存在时，:attribute 不能为空。',
    'string' => ':attribute 必须是字符串。',
    'unique' => ':attribute 已经存在。',
];
