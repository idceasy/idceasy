<?php
/**
 * 插件包：通用兼容层（compat 示例 / 脚手架）
 *
 * kind = compat：兼容第三方 IDC 系统。要兼容「idcaaa」这类系统时，
 * 复制本清单为 plugins/idcaaa.php、复制目录为 plugins/idcaaa/ 再改实现即可。
 *
 * 本包提供一个可配置的 HTTP 货源驱动，适用于「JSON 接口 + 固定字段」的简单系统。
 * 复杂系统（WHMCS / 魔方财务）请参照 plugins/whmcs、plugins/cube 写专用驱动。
 */
return [
    'id' => 'generic',
    'kind' => 'compat',
    'title' => '通用 HTTP 兼容层',
    'version' => '3.0.0',
    'vendor' => 'idceasy',
    'author' => 'idceasy',
    'description' => '通过可配置的 HTTP 接口对接任意第三方 IDC / 财务系统（REST/JSON），作为兼容层脚手架。',
    'icon' => 'plug',
    'fields' => [
        ['name' => 'api_url', 'label' => '上游地址', 'type' => 'text', 'help' => '对方接口根地址'],
        ['name' => 'key', 'label' => 'Token / Key', 'type' => 'password', 'help' => '写入 X-API-KEY 请求头'],
        ['name' => 'products_path', 'label' => '产品列表路径', 'type' => 'text', 'help' => '如 /api/products，留空则用 /products'],
        ['name' => 'ping_path', 'label' => '连通性路径', 'type' => 'text', 'help' => '如 /api/ping，留空则用 /ping'],
        ['name' => 'method', 'label' => '请求方法', 'type' => 'select', 'options' => ['POST' => 'POST', 'GET' => 'GET']],
        ['name' => 'id_field', 'label' => '产品 ID 字段', 'type' => 'text', 'default' => 'id'],
        ['name' => 'name_field', 'label' => '名称字段', 'type' => 'text', 'default' => 'name'],
        ['name' => 'price_field', 'label' => '价格字段', 'type' => 'text', 'default' => 'price'],
        ['name' => 'cycle_field', 'label' => '周期字段', 'type' => 'text', 'default' => 'cycle'],
        ['name' => 'currency_field', 'label' => '货币字段', 'type' => 'text', 'default' => 'currency'],
        ['name' => 'currency', 'label' => '默认货币', 'type' => 'text', 'default' => 'CNY'],
        ['name' => 'timeout', 'label' => '超时（秒）', 'type' => 'number', 'default' => '30'],
    ],
    'supplier' => [
        'name' => 'generic', 'label' => '通用 HTTP 兼容层',
        'class' => 'plugins\\generic\\Driver', 'file' => 'Driver.php',
    ],
];
