# 插件包（Bundle）规范

idceasy 3.0 起，把「与外部 IDC / 财务系统的对接」抽成**插件包**，核心不再硬编码任何一家。

- 原生内置：魔方财务（`plugins/cube`）、WHMCS（`plugins/whmcs`）。
- 第三方兼容层：任意系统按同一结构编写，放到 `plugins/` 根目录即可被发现。

## 目录结构

```
plugins/
  cube.php                 # 清单（魔方财务，原生内置）
  cube/
    Api.php                # 入站 API（对方调用本系统 /api/cube）
    Driver.php             # 出站货源驱动（本系统作为货源连接魔方上游）
  whmcs.php                # 清单（WHMCS，原生内置）
  whmcs/
    Api.php                # 入站 API（/api/whmcs）
    Client.php             # WHMCS 远程调用客户端
    Driver.php             # 出站货源驱动
  generic.php              # 清单（通用 HTTP 兼容层，compat 示例）
  generic/
    Driver.php             # 可配置的 HTTP 货源驱动
```

规则：**清单文件与目录同名**。清单 `plugins/{id}.php` 返回一个数组，目录 `plugins/{id}/` 存放该通道的具体实现。

## 兼容第三方系统（以 idcaaa 为例）

要兼容 `idcaaa` 这个系统，写一个兼容插件放在 plugins 根目录，再建一个同名文件夹：

```
plugins/
  idcaaa.php               # 兼容清单
  idcaaa/
    Api.php                # 若对方要调用本系统，提供入站处理类
    Driver.php             # 若本系统要把 idcaaa 当上游，提供货源驱动
    integration.php        # （可选）后台「对接」插件：拉取 / 推送客户
```

### 清单示例

```php
<?php
return [
    'id' => 'idcaaa',
    'kind' => 'compat',              // native = 原生内置；compat = 第三方兼容层
    'title' => 'IDCAAA 财务系统',
    'version' => '1.0.0',
    'vendor' => 'acme',
    'description' => '与 IDCAAA 双向对接。',
    'icon' => 'plug',
    // 共享配置字段（后台「对接通道」页展示）
    'fields' => [
        ['name' => 'api_url', 'label' => '上游地址', 'type' => 'text'],
        ['name' => 'key', 'label' => 'API Key', 'type' => 'password'],
    ],
    // 成员插件：会出现在对应类型的插件列表里
    'plugins' => [
        ['type' => 'integration', 'name' => 'idcaaa', 'file' => 'integration.php'],
    ],
    // 入站路由：对方调用本系统时命中，处理类需实现 call 方法
    'routes' => [
        ['method' => 'ANY', 'path' => '/api/idcaaa', 'file' => 'Api.php',
         'class' => 'plugins\\idcaaa\\Api', 'call' => 'index', 'csrf' => false],
    ],
    // 出站货源驱动：后台「货源 / 上游」里可选
    'supplier' => [
        'name' => 'idcaaa', 'label' => 'IDCAAA 上游',
        'class' => 'plugins\\idcaaa\\Driver', 'file' => 'Driver.php',
    ],
];
```

### 关键约定

1. **清单**：根目录 `plugins/{id}.php`，返回数组，必须含 `id` 与（`plugins` / `routes` / `supplier` 至少其一）。
2. **入站 API**：`routes` 里的处理类 `class` 用 `plugins\{id}\{File}` 命名空间，文件 `plugins/{id}/{File}.php`，由核心按 `require_once` 加载并实例化，调用 `call` 方法。处理类通常继承 `\think\Controller` 以复用 `$this->request`、`Response`。
3. **出站货源驱动**：`supplier.class` 继承 `\app\service\supplier\Driver`，实现 `test()`、`fetchProducts()`、`createService()`、`serviceAction()`、`fetchServices()`、`renewService()`。
4. **成员插件**：`plugins` 列表中的成员通过 `Plugin::discover($type)` 合并进对应类型列表，供后台配置；文件放在 `plugins/{id}/` 内。
5. **生命周期**：清单可提供 `install` / `uninstall` 回调；启用 / 停用通道在后台「对接通道」页操作。
6. **共享配置**：`fields` 定义的配置统一存于插件包记录（`type=bundle`），通过 `Plugin::bundleConfig($id)` 读取。

## 后台入口

- 系统 → 对接通道：启用 / 停用 / 配置 / 测试每个通道。
- 商品 → 货源 / 上游：新建货源时，驱动下拉会列出所有插件包声明的 `supplier`。
