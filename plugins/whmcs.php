<?php
/**
 * 插件包：WHMCS —— 原生内置对接
 *
 * kind = native：随核心分发，开箱即用。
 * 结构：plugins/whmcs.php（本清单）+ plugins/whmcs/（成员插件与处理类）
 *   - Api.php          入站 API（WHMCS 调用本系统 /api/whmcs）
 *   - Client.php       WHMCS 远程调用客户端
 *   - Driver.php       出站货源驱动（本系统作为货源连接 WHMCS 上游）
 *   - integration.php  后台「对接」插件（共享配置 + 连通性测试）
 */
return [
    'id' => 'whmcs',
    'kind' => 'native',
    'title' => 'WHMCS',
    'version' => '3.0.0',
    'vendor' => 'idceasy',
    'author' => 'idceasy',
    'description' => '与 WHMCS 双向对接：WHMCS 调用本系统 /api/whmcs，或本系统作为货源连接 WHMCS 上游。',
    'icon' => 'server',
    'fields' => [
        ['name' => 'api_url', 'label' => '上游地址', 'type' => 'text', 'help' => 'WHMCS 安装根地址，自动拼接 /includes/api.php'],
        ['name' => 'identifier', 'label' => 'API Identifier', 'type' => 'text'],
        ['name' => 'secret', 'label' => 'API Secret', 'type' => 'password'],
        ['name' => 'currency', 'label' => '结算货币', 'type' => 'text', 'help' => '默认 USD'],
        ['name' => 'timeout', 'label' => '超时（秒）', 'type' => 'number', 'default' => '30'],
        ['name' => 'verify_ssl', 'label' => '校验 SSL 证书', 'type' => 'checkbox', 'default' => '1'],
    ],
    'routes' => [
        ['method' => 'ANY', 'path' => '/api/whmcs', 'file' => 'Api.php', 'class' => 'plugins\\whmcs\\Api', 'call' => 'index', 'csrf' => false],
    ],
    'supplier' => [
        'name' => 'whmcs', 'label' => 'WHMCS（API）',
        'class' => 'plugins\\whmcs\\Driver', 'file' => 'Driver.php',
    ],
];
