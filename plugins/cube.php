<?php
/**
 * 插件包：魔方财务（Bridge v1）—— 原生内置对接
 *
 * kind = native：随核心分发，开箱即用。
 * 结构：plugins/cube.php（本清单）+ plugins/cube/（成员插件与处理类）
 *   - Api.php          入站 API（对方调用本系统 /api/cube）
 *   - Driver.php       出站货源驱动（本系统作为货源连接魔方财务上游）
 *   - integration.php  后台「对接」插件（共享配置 + 连通性测试）
 */
return [
    'id' => 'cube',
    'kind' => 'native',
    'title' => '魔方财务（Bridge v1）',
    'version' => '3.0.0',
    'vendor' => 'idceasy',
    'author' => 'idceasy',
    'description' => '与魔方财务（CubePanel）或任意实现 Bridge v1 协议的财务系统双向对接。',
    'icon' => 'cube',
    'fields' => [
        ['name' => 'api_url', 'label' => '上游地址', 'type' => 'text', 'help' => '对方站点根地址，自动拼接 /api/cube'],
        ['name' => 'key', 'label' => 'Bridge Key', 'type' => 'password', 'help' => '与对方 /api/cube 的 X-ICE-KEY 一致'],
        ['name' => 'sign', 'label' => '使用 HMAC 签名', 'type' => 'checkbox'],
        ['name' => 'currency', 'label' => '结算货币', 'type' => 'text', 'help' => '默认 CNY'],
        ['name' => 'timeout', 'label' => '超时（秒）', 'type' => 'number', 'default' => '30'],
        ['name' => 'verify_ssl', 'label' => '校验 SSL 证书', 'type' => 'checkbox', 'default' => '1'],
    ],
    'routes' => [
        ['method' => 'ANY', 'path' => '/api/cube', 'file' => 'Api.php', 'class' => 'plugins\\cube\\Api', 'call' => 'index', 'csrf' => false],
    ],
    'supplier' => [
        'name' => 'cube', 'label' => '魔方财务 / Bridge v1',
        'class' => 'plugins\\cube\\Driver', 'file' => 'Driver.php',
    ],
];
