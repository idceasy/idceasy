# idceasy 系统审视与 2.1 改进说明

版本：2.1.0  
范围：`Desktop/idceasy`（原生 PHP 8.1 + MySQL，零 Composer 依赖）

## 一、结论

这套系统的骨架完整：计费、域名、主机、工单、插件与双向对接都在。真正的问题集中在四类：

1. **会让功能直接失效的实现缺陷**：全站 16 处使用了一个不存在的哈希算法名，PHP 8 下会抛 `ValueError`，导致主机密码无法加密、支付验签与通知签名不可用。
2. **合规与财务闭环缺失**：没有实名认证、没有发票申请，`credit_limit` 字段有但结算不可用。
3. **安全边界不足**：登录锁定只在 Session、`api_rate_limit` 未实现、Referer 直接用于跳转、证件类文件未私有化。
4. **前端停留在模板示例层级**：排版、信息密度与云厂商客户中心有明显差距。

2.1 围绕以上四点完成改进，不削减既有功能，表结构与插件契约保持兼容（新增表与字段由升级器补齐）。

## 二、问题清单

### 严重（会导致真实故障）

| 编号 | 问题 | 影响 | 处理 |
|---|---|---|---|
| C1 | `hash('sha256', ...)` / `hash_hmac('sha256', ...)` 共 16 处 | PHP 8 抛 ValueError；`encrypt_str()` 失败，主机密码无法加密；Cube、Stripe、钉钉/飞书、腾讯云 TC3 签名全部不可用 | 改为 `sha256` |
| C2 | 实名认证完全缺失 | 不满足域名与境内主机实名要求，无法拦截未实名下单 | 新增 `verification` 插件类型、审核工作流、下单/域名前置校验 |
| C3 | 证件类文件若放 `public/` 可直接访问 | 身份证照片泄露风险 | 证件照存 `data/uploads/kyc`，后台鉴权路由读取 |
| C4 | 登录失败只记 Session | 清 Cookie 即可继续爆破 | 数据库按「账户 + IP」计数锁定 |
| C5 | `api_rate_limit` 配置未实现 | API Key 泄露后可无限调用 | `/api/v1` 按用户每分钟限流，超限 429 |
| C6 | `success()/error()` 直接跳 `HTTP_REFERER` | 开放重定向 | 校验 Referer 主机与路径 |
| C7 | 升级器用 `SHOW TABLES LIKE ?` / `SHOW COLUMNS ... LIKE ?` 检测表与字段 | MariaDB/MySQL 原生预处理不接受该占位符，检测恒为 false：`pending()` 永远非空、后台一直提示升级；若表存在则会重复 `ADD COLUMN` 导致升级失败 | 改用 `information_schema` 查询 |

### 业务缺口

| 能力 | 原状态 | 处理 |
|---|---|---|
| 实名认证 | 无 | 插件化渠道、个人/企业资料、审核日志、到期失效 |
| 发票 | 知识库提到，功能不存在 | 账单勾选、抬头/税号、后台开具、邮件通知 |
| 信用额度 | 字段存在但不可用 | 授信内挂账，余额可负，充值自动抵扣 |
| 实名复核 | 无 | `verify_expire_days` + 定时任务 `verify_expire` |
| 审核通知 | 无 | 通过/驳回邮件与通知事件 |

### 一致性与体验

- `paginate_links()` 返回 HTML，但模板用 `{paginate_links(...)}` 会被转义，分页显示源码。已改为 `{:paginate_links(...)}`。
- 后台菜单声明 `icon` 字段却从未渲染；侧栏无图标。
- 后台侧栏搜索框被全局 `input` 样式覆盖成白底，在深色侧栏上不可读。
- 工单附件使用 📎 表情，与专业界面语气不符。
- 首页、产品页与 `/domains` 门户视觉语言不统一。

## 三、2.1 交付内容

### 3.1 实名认证（verification）

- 插件类型 `verification`，基类 `plugins\Verification`：
  - `submit(array $data, array $files): array` 返回 `approved / pending / rejected`
  - `query(string $ref)` 查询异步结果
  - `manual()` 标记是否走人工审核
- 内置渠道：`manual`（人工审核）、`idcard_local`（身份证校验位/年龄）、`aliyun_market`（AppCode 云市场接口）
- 数据模型：`ice_verification`、`ice_verification_log`，用户表增加 `verify_status / verify_type / verify_name / verify_at / verify_expires_at`
- 客户侧 `/user/verify`：状态卡、驳回原因、个人/企业表单、证件上传、材料预览、审核时间线
- 后台 `/admin/verifications`：待审队列、筛选、详情、鉴权图片、通过/驳回、上游复查
- 强制校验：`Billing::createOrder()` 与结算页按普通订单/域名订单分别校验，API 下单同样受控
- 钩子：`user.verify_submitted`、`user.verified`、`user.verify_rejected`、`user.verify_expired`

### 3.2 发票

- `ice_invoice_request`：一张申请可含多张已支付账单
- 客户侧 `/user/invoices`：勾选账单、抬头类型切换、开票记录
- 后台 `/admin/invoice-requests`：待处理/已开具/已驳回，填写发票号后自动发邮件

### 3.3 信用额度

- `Billing::payWithCredit()`：授信内挂账，余额转负；充值自动抵扣
- 账单支付页显示可用额度并提供「额度支付」，结算页展示可用额度

### 3.4 安全

- 16 处无效哈希算法修复
- 登录保护落库 `ice_login_attempt`，管理员登录同样生效
- API v1 限流
- Referer 跳转校验
- 证件文件私有化与鉴权读取
- HTTPS 下增加 HSTS，补充 `Permissions-Policy`
- 分页转义修复

### 3.5 界面

- 前台重做设计系统：深海军蓝 + 电光蓝、8px 间距、统一圆角/描边/阴影、等宽数字
- 首页：工程网格 Hero、域名查询、业务统计、能力矩阵、公告
- 页头：联系条、当前页高亮、购物车计数、登录态操作区
- 页脚：公司信息、产品/支持/条款三列
- 登录/注册：深色品牌侧栏 + 表单侧栏
- 会员中心：分组图标导航、实名入口、快捷操作
- 后台：深色图标侧栏、菜单筛选、面包屑、待办徽标、统一表格/表单/按钮
- 内联 SVG 图标系统，无 CDN、无图标字体

## 四、升级步骤

1. 备份数据库、`config/database.php`、`template/`、`plugins/`。
2. 覆盖程序文件。
3. 访问 `/upgrade.php`（管理员登录）或执行 `php upgrade.php --force`。升级会创建 4 张新表并为 `user` 增加实名字段。
4. 后台「插件 - 实名认证渠道」配置渠道（默认 `manual`）。
5. 后台「设置 - 实名认证」决定是否强制下单/域名实名。新安装默认开启强制，存量安装升级后默认关闭，避免瞬间阻断客户。
6. 确认 `data/` 可写（证件图片写入 `data/uploads/kyc`）。
7. 确认计划任务包含 `verify_expire`。

## 五、验证

- 全量 PHP 语法检查通过。
- 96 个模板编译为 PHP 后语法检查通过；关键页面严格错误级别渲染通过。
- 首页、结算、实名提交、发票中心、后台实名列表/详情完成 1440px 静态渲染检查。
- 未连接真实 MySQL、支付、注册商环境，外部接口流程仍需在测试站验证。

## 六、仍建议关注

- 库存扣减时机：目前开通时扣减，高并发可能超卖，建议下单锁定 + 超时释放。
- 工单 SLA：只有部门、优先级与状态，没有指派、首次响应/解决时限。
- 联盟提现：有佣金与余额，没有提现申请与打款流水。
- 数据库备份/恢复 UI：依赖运维手工备份。
- 优惠码精细化：缺少每用户限用、限定产品/分组、首单专享。
- 发票红冲与税控：只做申请/开具状态，未接税控设备。
- 支付回调金额硬校验：应由各网关验签后再加一层「不得超过应收」。
- 2FA 恢复码：TOTP 丢失后只能数据库恢复。
- 上线后删除 `install.php`。
