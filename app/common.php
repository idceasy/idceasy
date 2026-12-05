<?php
/**
 * idceasy - 全局辅助函数
 * 前台模板与插件均可直接调用。
 */
use think\Config;
use think\Db;
use think\Request;
use think\Response;
use think\Session;
use think\Plugin;

/* ------------------------------------------------------------------
 * 配置
 * ------------------------------------------------------------------ */
function cfg(?string $key = null, $default = null)
{
    if (!array_key_exists('ice_cfg_cache', $GLOBALS)) {
        $cache = [];
        try {
            foreach (Db::table('config')->select() as $row) $cache[$row['k']] = $row['v'];
        } catch (\Throwable $e) {
            $cache = [];
        }
        $GLOBALS['ice_cfg_cache'] = $cache;
    }
    $cache = $GLOBALS['ice_cfg_cache'];
    if ($key === null) return $cache;
    return array_key_exists($key, $cache) ? $cache[$key] : $default;
}

function cfg_set(string $key, $value): void
{
    cfg();
    $exists = Db::table('config')->where('k', $key)->find();
    if ($exists) Db::table('config')->where('k', $key)->update(['v' => (string)$value]);
    else Db::table('config')->insert(['k' => $key, 'v' => (string)$value]);
    $GLOBALS['ice_cfg_cache'][$key] = (string)$value;
}

function db(string $table)
{
    return Db::table($table);
}

/* ------------------------------------------------------------------
 * 输出与 URL
 * ------------------------------------------------------------------ */
function e($value): string
{
    if (is_array($value) || is_object($value)) return '';
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = '', array $params = []): string
{
    $base = Request::instance()->base();
    $path = '/' . ltrim($path, '/');
    if ($path === '/') {
        $href = $base . '/';
    } else {
        $rewrite = (string)cfg('url_rewrite', '1') === '1';
        $href = $base . ($rewrite ? '' : '/index.php') . $path;
    }
    if ($params) $href .= (str_contains($href, '?') ? '&' : '?') . http_build_query($params);
    return $href;
}

function admin_url(string $path = '', array $params = []): string
{
    return url('/admin' . '/' . ltrim($path, '/'), $params);
}

function asset(string $path): string
{
    $file = BASE_PATH . '/public/assets/' . ltrim($path, '/');
    $ver = is_file($file) ? filemtime($file) : 1;
    return Request::instance()->base() . '/public/assets/' . ltrim($path, '/') . '?v=' . $ver;
}

function redirect(string $path): Response
{
    return Response::redirect(str_starts_with($path, 'http') ? $path : url($path));
}

/* ------------------------------------------------------------------
 * 当前用户 / 管理员
 * ------------------------------------------------------------------ */
function current_user(bool $refresh = false): ?array
{
    static $user = null, $loaded = false;
    if ($refresh) { $loaded = false; $user = null; }
    if ($loaded) return $user;
    $loaded = true;
    $uid = (int)Session::get('uid');
    if (!$uid) return null;
    try {
        $user = Db::table('user')->where('id', $uid)->find();
    } catch (\Throwable $e) {
        return null;
    }
    if (!$user || (int)$user['status'] !== 1) {
        $user = null;
        Session::forget('uid');
    }
    return $user;
}

function current_admin(bool $refresh = false): ?array
{
    static $admin = null, $loaded = false;
    if ($refresh) { $loaded = false; $admin = null; }
    if ($loaded) return $admin;
    $loaded = true;
    $aid = (int)Session::get('aid');
    if (!$aid) return null;
    try {
        $admin = Db::table('admin')->where('id', $aid)->find();
    } catch (\Throwable $e) {
        return null;
    }
    if (!$admin || (int)$admin['status'] !== 1) {
        $admin = null;
        Session::forget('aid');
    }
    return $admin;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

/* ------------------------------------------------------------------
 * 金额与货币
 * ------------------------------------------------------------------ */
function currency_info(?string $code = null): array
{
    static $all = null;
    if ($all === null) {
        $all = [];
        try {
            foreach (Db::table('currency')->select() as $c) $all[$c['code']] = $c;
        } catch (\Throwable $e) {}
    }
    $code = $code ?: (current_user()['currency'] ?? cfg('currency', 'CNY'));
    $c = $all[$code] ?? null;
    if (!$c) $c = ['code' => $code, 'symbol' => '¥', 'rate' => 1, 'prefix' => 1];
    $c['rate'] = (float)$c['rate'] ?: 1;
    return $c;
}

function money($amount, ?string $code = null): string
{
    $c = currency_info($code);
    $amount = (float)$amount;
    $formatted = number_format($amount, 2, '.', ',');
    return (int)$c['prefix'] === 1 ? $c['symbol'] . $formatted : $formatted . ' ' . $c['symbol'];
}

/** 站点基准货币（后台定价统一使用基准货币存储） */
function base_currency(): string
{
    return strtoupper((string)cfg('currency', 'CNY')) ?: 'CNY';
}

/** 1 基准货币可兑换的外币数量 */
function currency_rate(?string $code = null): float
{
    $c = currency_info($code);
    $rate = (float)($c['rate'] ?? 1);
    return $rate > 0 ? $rate : 1.0;
}

/** 任意货币之间换算：基准 = amount / rate(from)，结果 = 基准 × rate(to) */
function convert_currency(float $amount, ?string $from = null, ?string $to = null): float
{
    $from = strtoupper((string)($from ?: base_currency()));
    $to = strtoupper((string)($to ?: (current_user()['currency'] ?? base_currency())));
    if ($from === $to) return round($amount, 2);
    $base = $amount / currency_rate($from);
    return round($base * currency_rate($to), 2);
}

/** 当前展示货币 */
function display_currency(): string
{
    $user = current_user();
    return strtoupper((string)($user['currency'] ?? cfg('currency', 'CNY'))) ?: 'CNY';
}

function add_months(int $months, ?string $from = null, bool $keepTime = false): string
{
    $ts = $from ? strtotime($from) : time();
    if (!$ts) $ts = time();
    $date = new \DateTime(date('Y-m-d H:i:s', $ts));
    $day = (int)$date->format('j');
    $date->setDate((int)$date->format('Y'), (int)$date->format('n'), 1);
    $date->modify(($months >= 0 ? '+' : '') . $months . ' months');
    $lastDay = (int)$date->format('t');
    $date->setDate((int)$date->format('Y'), (int)$date->format('n'), min($day, $lastDay));
    return $date->format($keepTime ? 'Y-m-d H:i:s' : 'Y-m-d');
}

function cycle_text(string $cycle): string
{
    return [
        'monthly' => '月付', 'quarterly' => '季付', 'semiannual' => '半年付',
        'annual' => '年付', 'biennial' => '两年付', 'triennial' => '三年付',
        'onetime' => '一次性',
    ][$cycle] ?? $cycle;
}

function cycle_months(string $cycle): int
{
    return ['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6, 'annual' => 12,
        'biennial' => 24, 'triennial' => 36, 'onetime' => 0][$cycle] ?? 1;
}

function cycles(): array
{
    return ['monthly', 'quarterly', 'semiannual', 'annual', 'biennial', 'triennial'];
}

function format_bytes($bytes, int $precision = 2): string
{
    $bytes = (float)$bytes;
    $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) { $bytes /= 1024; $i++; }
    return round($bytes, $precision) . ' ' . $units[$i];
}

function status_text(?string $status): string
{
    return [
        'pending' => '待处理', 'unpaid' => '未支付', 'paid' => '已支付', 'active' => '正常',
        'suspended' => '已暂停', 'terminated' => '已终止', 'cancelled' => '已取消',
        'refunded' => '已退款', 'fraud' => '风险订单', 'open' => '待回复', 'answered' => '已回复',
        'customer_reply' => '客户回复', 'closed' => '已关闭', 'expired' => '已过期',
        'transferred' => '已转出', 'pending_transfer' => '转入中', 'transferring' => '转入中',
        'failed' => '失败', 'success' => '成功', 'completed' => '已完成', 'processing' => '处理中',
        'unverified' => '未验证', 'verified' => '已验证', 'disabled' => '已禁用',
        'inactive' => '未激活', 'overdue' => '已逾期', 'cancelling' => '待取消', 'deleted' => '已删除',
        'high' => '高', 'medium' => '中', 'low' => '低', 'urgent' => '紧急', 'normal' => '普通',
        'none' => '未认证', 'approved' => '已认证', 'rejected' => '未通过', 'issued' => '已开具',
        'requested' => '已申请', 'reviewing' => '审核中',
    ][$status] ?? (string)$status;
}

function status_class(?string $status): string
{
    return [
        'paid' => 'ok', 'active' => 'ok', 'success' => 'ok', 'completed' => 'ok', 'answered' => 'ok',
        'verified' => 'ok', 'approved' => 'ok', 'issued' => 'ok',
        'unpaid' => 'warn', 'pending' => 'warn', 'open' => 'warn', 'processing' => 'warn',
        'customer_reply' => 'warn', 'pending_transfer' => 'warn', 'transferring' => 'warn', 'cancelling' => 'warn',
        'suspended' => 'danger', 'terminated' => 'danger', 'cancelled' => 'muted',
        'refunded' => 'muted', 'fraud' => 'danger', 'failed' => 'danger', 'expired' => 'danger',
        'overdue' => 'danger', 'closed' => 'muted', 'inactive' => 'muted', 'deleted' => 'muted',
        'rejected' => 'danger', 'requested' => 'warn', 'reviewing' => 'warn',
    ][$status] ?? 'muted';
}

/** 实名状态文案（与订单状态分开，避免 pending 显示成「待处理」） */
function verify_status_text(?string $status): string
{
    return [
        'none' => '未认证', 'pending' => '审核中', 'approved' => '已认证',
        'rejected' => '未通过', 'expired' => '已过期',
    ][$status ?? 'none'] ?? (string)$status;
}

/* ------------------------------------------------------------------
 * 编号 / 字符串 / 时间
 * ------------------------------------------------------------------ */
function now(): string
{
    return date('Y-m-d H:i:s');
}

function today(): string
{
    return date('Y-m-d');
}

function random_str(int $len = 16, string $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'): string
{
    $out = '';
    $max = strlen($chars) - 1;
    for ($i = 0; $i < $len; $i++) $out .= $chars[random_int(0, $max)];
    return $out;
}

function order_no(): string
{
    return (string)cfg('order_prefix', 'O') . date('YmdHis') . random_int(1000, 9999);
}

function invoice_no(): string
{
    return (string)cfg('invoice_prefix', 'INV') . date('Ymd') . random_int(10000, 99999);
}

function generate_password(int $len = 12): string
{
    return random_str($len, 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789!@#%');
}

function password_min_length(): int
{
    return max(6, (int)cfg('password_min_length', 8));
}

function mask_email(string $email): string
{
    [$name, $domain] = array_pad(explode('@', $email, 2), 2, '');
    if ($domain === '') return $email;
    $keep = max(1, min(2, strlen($name)));
    return substr($name, 0, $keep) . '***@' . $domain;
}

function first_char(string $text): string
{
    return mb_strtoupper(mb_substr(trim($text), 0, 1));
}

function client_ip(): string
{
    return Request::instance()->ip();
}

function next_due(string $cycle, ?string $from = null): string
{
    $months = cycle_months($cycle);
    if ($months <= 0) return $from ? date('Y-m-d H:i:s', strtotime($from)) : now();
    return add_months($months, $from, true);
}

/* ------------------------------------------------------------------
 * CSRF / 闪存
 * ------------------------------------------------------------------ */
function csrf_token(): string
{
    return Session::token();
}

function csrf_field(): string
{
    return '<input type="hidden" name="_token" value="' . e(Session::token()) . '">';
}

function old(string $key, $default = '')
{
    $old = Session::get('_old', []);
    return $old[$key] ?? $default;
}

/* ------------------------------------------------------------------
 * 购物车
 * ------------------------------------------------------------------ */
function cart(): array
{
    return Session::get('cart', []);
}

function cart_save(array $items): void
{
    Session::set('cart', $items);
}

function cart_add(array $item): string
{
    $item += ['qty' => 1, 'options' => [], 'domain' => '', 'cycle' => 'monthly', 'type' => 'product'];
    $key = substr(md5($item['type'] . '|' . ($item['product_id'] ?? 0) . '|' . ($item['domain'] ?? '') . '|' . ($item['cycle'] ?? '') . '|' . ($item['registrar'] ?? '') . '|' . ($item['auth_code'] ?? '') . '|' . json_encode($item['options'] ?? [])), 0, 12);
    $items = cart();
    if (isset($items[$key])) $items[$key]['qty'] += (int)$item['qty'];
    else $items[$key] = $item + ['key' => $key];
    cart_save($items);
    return $key;
}

function cart_update(string $key, int $qty): void
{
    $items = cart();
    if (isset($items[$key])) {
        if ($qty <= 0) unset($items[$key]);
        else $items[$key]['qty'] = $qty;
        cart_save($items);
    }
}

function cart_remove(string $key): void
{
    $items = cart();
    unset($items[$key]);
    cart_save($items);
}

function cart_clear(): void
{
    Session::forget('cart');
}

function cart_count(): int
{
    $n = 0;
    foreach (cart() as $item) $n += (int)($item['qty'] ?? 1);
    return $n;
}

function cart_total(): float
{
    $total = 0;
    foreach (cart() as $item) {
        if (($item['type'] ?? '') === 'domain' || ($item['type'] ?? '') === 'transfer') {
            $price = convert_currency((float)($item['price'] ?? 0), (string)($item['currency'] ?? base_currency()), display_currency());
            $total += $price * (int)($item['qty'] ?? 1);
            continue;
        }
        $p = product_price((int)($item['product_id'] ?? 0), $item['cycle'] ?? 'monthly');
        $total += ((float)$p['price'] + (float)$p['setup_fee']) * (int)($item['qty'] ?? 1);
    }
    return round($total, 2);
}

/**
 * 产品价格：数据库中的金额按 pricing.currency 存储，返回当前展示货币金额。
 * 返回 price/setup_fee 为展示货币；base_price/base_setup_fee 为基准货币。
 */
function product_price(int $productId, string $cycle, ?string $currency = null): array
{
    $row = Db::table('pricing')->where(['product_id' => $productId, 'cycle' => $cycle, 'enabled' => 1])->find();
    if (!$row) $row = Db::table('pricing')->where(['product_id' => $productId, 'enabled' => 1])->order('price')->find();
    $from = strtoupper((string)($row['currency'] ?? base_currency())) ?: base_currency();
    $to = strtoupper((string)($currency ?: display_currency()));
    $price = (float)($row['price'] ?? 0);
    $setup = (float)($row['setup_fee'] ?? 0);
    return [
        'price' => convert_currency($price, $from, $to),
        'setup_fee' => convert_currency($setup, $from, $to),
        'currency' => $to,
        'base_price' => convert_currency($price, $from, base_currency()),
        'base_setup_fee' => convert_currency($setup, $from, base_currency()),
        'source_currency' => $from,
    ];
}

/* ------------------------------------------------------------------
 * 导航 / 分页 / 钩子
 * ------------------------------------------------------------------ */
function nav_menu(): array
{
    static $menu = null;
    if ($menu !== null) return $menu;
    $menu = [];
    try {
        foreach (Db::table('product_group')->where('hidden', 0)->order('sort')->select() as $g) {
            $menu[] = ['title' => $g['name'], 'url' => url('/products', ['group' => $g['id']])];
        }
        $menu[] = ['title' => '域名注册', 'url' => url('/domains')];
        // 单页放在页脚，避免顶部导航过长
        $menu[] = ['title' => '帮助中心', 'url' => url('/kb')];
        $menu[] = ['title' => '公告', 'url' => url('/announcements')];
    } catch (\Throwable $e) {}
    $menu = Plugin::filter('nav.menu', $menu);
    return $menu;
}

function paginate_links(array $pagination, string $baseUrl): string
{
    if (($pagination['pages'] ?? 1) <= 1) return '';
    $page = (int)$pagination['page'];
    $pages = (int)$pagination['pages'];
    $sep = str_contains($baseUrl, '?') ? '&' : '?';
    $html = '<nav class="pager">';
    $prev = max(1, $page - 1);
    $next = min($pages, $page + 1);
    $html .= '<a class="pager__item' . ($page <= 1 ? ' is-disabled' : '') . '" href="' . e($baseUrl . $sep . 'page=' . $prev) . '">上一页</a>';
    for ($i = max(1, $page - 2); $i <= min($pages, $page + 2); $i++) {
        $html .= '<a class="pager__item' . ($i === $page ? ' is-active' : '') . '" href="' . e($baseUrl . $sep . 'page=' . $i) . '">' . $i . '</a>';
    }
    $html .= '<a class="pager__item' . ($page >= $pages ? ' is-disabled' : '') . '" href="' . e($baseUrl . $sep . 'page=' . $next) . '">下一页</a>';
    return $html . '</nav>';
}

function hook(string $event, ...$args): array
{
    return Plugin::hook($event, ...$args);
}

/* ------------------------------------------------------------------
 * 日志
 * ------------------------------------------------------------------ */
function log_write(string $channel, string $message, array $context = []): void
{
    $dir = DATA_PATH . '/logs';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $file = $dir . '/' . preg_replace('/[^a-z0-9_\-]/i', '', $channel) . '-' . date('Y-m-d') . '.log';
    if (is_file($file) && filesize($file) > 5 * 1024 * 1024) @rename($file, $file . '.1');
    $line = '[' . date('Y-m-d H:i:s') . '] [' . client_ip() . '] ' . $message;
    if ($context) $line .= ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    @file_put_contents($file, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}

/* ------------------------------------------------------------------
 * 邮件模板渲染
 * ------------------------------------------------------------------ */
function mail_template(string $code, array $vars = []): array
{
    $tpl = Db::table('email_template')->where('code', $code)->find();
    if (!$tpl) return ['subject' => $code, 'body' => json_encode($vars, JSON_UNESCAPED_UNICODE)];
    $subject = $tpl['subject'];
    $body = $tpl['body'];
    foreach ($vars as $k => $v) {
        $subject = str_replace('{{' . $k . '}}', (string)$v, $subject);
        $body = str_replace('{{' . $k . '}}', (string)$v, $body);
    }
    $body = str_replace('{{site_name}}', cfg('site_name', 'idceasy'), $body);
    $body = str_replace('{{site_url}}', rtrim(cfg('site_url', ''), '/'), $body);
    return ['subject' => $subject, 'body' => $body];
}

/* ------------------------------------------------------------------
 * 加密（用于主机密码、服务器密码）
 * ------------------------------------------------------------------ */
function app_key(): string
{
    return (string)Config::get('database.app_key', 'idceasy-default-key-change-me');
}

function encrypt_str(?string $plain): string
{
    if ($plain === null || $plain === '') return '';
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', hash('SHA256', app_key(), true), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) return $plain;
    return 'enc:' . base64_encode($iv . $tag . $cipher);
}

function decrypt_str(?string $value): string
{
    if (!$value) return '';
    if (!str_starts_with($value, 'enc:')) return $value;
    $raw = base64_decode(substr($value, 4), true);
    if ($raw === false || strlen($raw) < 29) return '';
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', hash('SHA256', app_key(), true), OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? '' : $plain;
}

/* ------------------------------------------------------------------
 * 绝对地址 / 权限
 * ------------------------------------------------------------------ */
function abs_url(string $path = ''): string
{
    $configured = trim((string)cfg('site_url', ''));
    if ($configured !== '') return rtrim($configured, '/') . ($path === '' ? '' : '/' . ltrim($path, '/'));
    return Request::instance()->scheme() . '://' . Request::instance()->host() . url($path);
}

function can(string $permission): bool
{
    $admin = current_admin();
    if (!$admin) return false;
    if ($permission === '*') return true;
    if ((int)$admin['role_id'] === 1) return true;
    $aliases = [
        'invoice.markPaid' => 'invoice.paid', 'invoice.printView' => 'invoice.detail',
        'client.loginAs' => 'client.login', 'client.verify' => 'client.update',
        'template.save' => 'template.edit', 'template.create' => 'template.edit', 'template.switch' => 'template.edit',
        // 兼容旧角色：客服已有 client.* 即可审核实名，财务已有 invoice.* 即可处理开票
        'verification.index' => 'client.view', 'verification.view' => 'client.view',
        'verification.detail' => 'client.view',
        'verification.review' => 'client.update', 'verification.query' => 'client.view',
        'invoice_request.index' => 'invoice.view', 'invoice_request.view' => 'invoice.view',
        'invoice_request.issue' => 'invoice.paid', 'invoice_request.reject' => 'invoice.paid',
    ];
    $candidates = [$permission];
    if (isset($aliases[$permission])) $candidates[] = $aliases[$permission];
    if (str_ends_with($permission, '.view')) $candidates[] = substr($permission, 0, -5) . '.index';
    if (str_ends_with($permission, '.index')) $candidates[] = substr($permission, 0, -6) . '.view';
    static $cache = [];
    $rid = (int)$admin['role_id'];
    if (!isset($cache[$rid])) {
        $role = Db::table('admin_role')->where('id', $rid)->find();
        $cache[$rid] = $role ? (json_decode((string)$role['permissions'], true) ?: []) : [];
    }
    foreach ($candidates as $candidate) {
        foreach ($cache[$rid] as $p) {
            if ($p === '*' || $p === $candidate) return true;
            if (str_ends_with($p, '.*') && str_starts_with($candidate, substr($p, 0, -1))) return true;
            if (str_ends_with($candidate, '.*') && str_starts_with((string)$p, substr($candidate, 0, -1))) return true;
        }
    }
    return false;
}

/* ------------------------------------------------------------------
 * 后台菜单
 * ------------------------------------------------------------------ */
function class_basename($class): string
{
    $name = is_object($class) ? get_class($class) : (string)$class;
    $pos = strrpos($name, '\\');
    return $pos === false ? $name : substr($name, $pos + 1);
}

function admin_menu(): array
{
    $menu = [
        ['title' => '概览', 'items' => [
            ['title' => '仪表盘', 'url' => admin_url('/'), 'perm' => 'dashboard.index', 'icon' => 'grid'],
        ]],
        ['title' => '业务', 'items' => [
            ['title' => '客户', 'url' => admin_url('/clients'), 'perm' => 'client.index', 'icon' => 'users'],
            ['title' => '实名认证', 'url' => admin_url('/verifications'), 'perm' => 'verification.index', 'icon' => 'shield-check'],
            ['title' => '订单', 'url' => admin_url('/orders'), 'perm' => 'order.index', 'icon' => 'cart'],
            ['title' => '账单', 'url' => admin_url('/invoices'), 'perm' => 'invoice.index', 'icon' => 'file'],
            ['title' => '开票申请', 'url' => admin_url('/invoice-requests'), 'perm' => 'invoice_request.index', 'icon' => 'receipt'],
            ['title' => '域名', 'url' => admin_url('/domains'), 'perm' => 'domain.index', 'icon' => 'globe'],
            ['title' => '服务', 'url' => admin_url('/hosts'), 'perm' => 'host.index', 'icon' => 'server'],
            ['title' => '工单', 'url' => admin_url('/tickets'), 'perm' => 'ticket.index', 'icon' => 'chat'],
        ]],
        ['title' => '商品', 'items' => [
            ['title' => '产品', 'url' => admin_url('/products'), 'perm' => 'product.index', 'icon' => 'box'],
            ['title' => '产品分组', 'url' => admin_url('/data/product_group'), 'perm' => 'product.index', 'icon' => 'layers'],
            ['title' => '货源 / 上游', 'url' => admin_url('/suppliers'), 'perm' => 'supplier.index', 'icon' => 'cloud'],
            ['title' => '域名定价', 'url' => admin_url('/data/tld'), 'perm' => 'domain.index', 'icon' => 'tag'],
            ['title' => '优惠码', 'url' => admin_url('/data/coupon'), 'perm' => 'invoice.index', 'icon' => 'percent'],
            ['title' => '服务器', 'url' => admin_url('/servers'), 'perm' => 'server.index', 'icon' => 'cpu'],
            ['title' => '服务器分组', 'url' => admin_url('/data/server_group'), 'perm' => 'server.index', 'icon' => 'layers'],
            ['title' => '税率', 'url' => admin_url('/data/tax_rule'), 'perm' => 'setting.index', 'icon' => 'percent'],
        ]],
        ['title' => '内容', 'items' => [
            ['title' => '公告', 'url' => admin_url('/data/announcement'), 'perm' => 'content.index', 'icon' => 'bell'],
            ['title' => '单页', 'url' => admin_url('/data/page'), 'perm' => 'content.index', 'icon' => 'file'],
            ['title' => '知识库', 'url' => admin_url('/data/kb_article'), 'perm' => 'content.index', 'icon' => 'book'],
            ['title' => '邮件模板', 'url' => admin_url('/data/email_template'), 'perm' => 'content.index', 'icon' => 'mail'],
            ['title' => '知识库分类', 'url' => admin_url('/data/kb_category'), 'perm' => 'content.index', 'icon' => 'book'],
            ['title' => '下载中心', 'url' => admin_url('/data/download'), 'perm' => 'content.index', 'icon' => 'file'],
            ['title' => '预设回复', 'url' => admin_url('/data/canned_reply'), 'perm' => 'ticket.index', 'icon' => 'chat'],
        ]],
        ['title' => '系统', 'items' => [
            ['title' => '插件', 'url' => admin_url('/plugins'), 'perm' => 'plugin.index', 'icon' => 'plug'],
            ['title' => '对接通道', 'url' => admin_url('/plugin-bundles'), 'perm' => 'plugin.index', 'icon' => 'plug'],
            ['title' => '自定义字段', 'url' => admin_url('/data/custom_field'), 'perm' => 'custom.index', 'icon' => 'tag'],
            ['title' => '自定义菜单', 'url' => admin_url('/data/admin_menu'), 'perm' => 'custom.index', 'icon' => 'layout'],
            ['title' => '模板', 'url' => admin_url('/templates'), 'perm' => 'template.index', 'icon' => 'layout'],
            ['title' => '员工', 'url' => admin_url('/data/staff'), 'perm' => 'staff.index', 'icon' => 'shield'],
            ['title' => '角色权限', 'url' => admin_url('/roles'), 'perm' => 'staff.index', 'icon' => 'shield'],
            ['title' => '货币', 'url' => admin_url('/data/currency'), 'perm' => 'setting.index', 'icon' => 'tag'],
            ['title' => '设置', 'url' => admin_url('/settings'), 'perm' => 'setting.index', 'icon' => 'settings'],
            ['title' => '自定义配置', 'url' => admin_url('/settings/custom'), 'perm' => 'setting.custom', 'icon' => 'tag'],
            ['title' => '报表', 'url' => admin_url('/reports'), 'perm' => 'report.index', 'icon' => 'chart'],
            ['title' => '日志', 'url' => admin_url('/logs'), 'perm' => 'log.index', 'icon' => 'list'],
            ['title' => '定时任务', 'url' => admin_url('/cron'), 'perm' => 'cron.index', 'icon' => 'clock'],
        ]],
    ];

    $append = function (string $group, array $item) use (&$menu): void {
        foreach ($menu as &$g) {
            if ($g['title'] === $group) {
                $g['items'][] = $item;
                unset($g);
                return;
            }
        }
        unset($g);
        $menu[] = ['title' => $group ?: '自定义', 'items' => [$item]];
    };

    try {
        foreach (Db::table('admin_menu')->where('status', 1)->order('sort')->order('id')->select() as $row) {
            $append((string)($row['group_title'] ?: '自定义'), [
                'title' => (string)$row['title'],
                'url' => (string)$row['url'],
                'perm' => (string)($row['perm'] ?: '*'),
                'icon' => (string)($row['icon'] ?: 'link'),
                'target' => (string)($row['target'] ?? ''),
            ]);
        }
    } catch (\Throwable $e) {}

    foreach (Plugin::adminMenu() as $item) {
        $append((string)($item['group'] ?? '扩展'), [
            'title' => (string)($item['title'] ?? ''),
            'url' => (string)($item['url'] ?? '#'),
            'perm' => (string)($item['perm'] ?? 'plugin.view'),
            'icon' => (string)($item['icon'] ?? 'plug'),
            'target' => (string)($item['target'] ?? ''),
        ]);
    }

    // 待办数量：失败时忽略（升级前相关表可能不存在）
    try {
        $pending = [
            '实名认证' => Db::table('verification')->where('status', 'pending')->count(),
            '开票申请' => Db::table('invoice_request')->where('status', 'pending')->count(),
            '工单' => Db::table('ticket')->whereIn('status', ['open', 'customer_reply'])->count(),
        ];
        foreach ($menu as &$group) {
            foreach ($group['items'] as &$item) {
                $n = $pending[$item['title']] ?? 0;
                if ($n > 0) $item['badge'] = (string)$n;
            }
            unset($item);
        }
        unset($group);
    } catch (\Throwable $e) {
    }

    return Plugin::filter('admin.menu', $menu);
}

/** 后台权限目录：用于角色权限矩阵与插件权限声明 */
function admin_permissions(): array
{
    return [
        '概览' => ['dashboard' => ['index' => '查看仪表盘']],
        '客户' => ['client' => ['index' => '查看列表', 'detail' => '查看详情', 'create' => '新建', 'update' => '编辑', 'delete' => '删除', 'balance' => '调整余额', 'mail' => '发送邮件', 'login' => '代登录', 'verify' => '人工核验实名']],
        '实名认证' => ['verification' => ['index' => '查看列表', 'detail' => '查看详情', 'review' => '审核', 'query' => '查询上游结果']],
        '订单' => ['order' => ['index' => '查看列表', 'detail' => '查看详情', 'status' => '修改状态', 'activate' => '手动开通', 'delete' => '删除', 'export' => '导出']],
        '账单' => ['invoice' => ['index' => '查看列表', 'detail' => '查看详情', 'create' => '创建账单', 'paid' => '手动入账', 'refund' => '退款', 'cancel' => '取消', 'send' => '发送提醒', 'delete' => '删除', 'export' => '导出']],
        '开票' => ['invoice_request' => ['index' => '查看列表', 'issue' => '开具发票', 'reject' => '驳回']],
        '域名' => ['domain' => ['index' => '查看列表', 'detail' => '查看详情', 'create' => '添加', 'action' => '执行操作', 'delete' => '删除', 'export' => '导出']],
        '服务' => ['host' => ['index' => '查看列表', 'detail' => '查看详情', 'create' => '创建', 'action' => '执行操作', 'delete' => '删除', 'export' => '导出']],
        '服务器' => ['server' => ['index' => '查看列表', 'edit' => '添加/编辑', 'test' => '测试连接', 'delete' => '删除']],
        '工单' => ['ticket' => ['index' => '查看列表', 'detail' => '查看详情', 'reply' => '回复', 'status' => '修改状态', 'delete' => '删除', 'export' => '导出']],
        '产品' => ['product' => ['index' => '查看列表', 'edit' => '添加/编辑', 'pricing' => '定价', 'options' => '可配置选项', 'delete' => '删除', 'export' => '导出']],
        '货源' => ['supplier' => ['index' => '查看列表', 'edit' => '添加/编辑', 'pull' => '拉取产品', 'sync' => '同步服务', 'delete' => '删除', 'export' => '导出']],
        '内容' => ['content' => ['index' => '查看列表', 'edit' => '添加/编辑', 'delete' => '删除', 'export' => '导出']],
        '插件' => ['plugin' => ['index' => '查看列表', 'config' => '配置', 'toggle' => '启用/停用', 'test' => '测试', 'sync' => '同步', 'install' => '安装', 'delete' => '删除', 'view' => '访问插件页面']],
        '模板' => ['template' => ['index' => '查看', 'edit' => '编辑', 'save' => '保存', 'create' => '新建', 'delete' => '删除', 'switch' => '切换主题']],
        '设置' => ['setting' => ['index' => '查看设置', 'save' => '保存设置', 'custom' => '自定义配置']],
        '报表' => ['report' => ['index' => '查看报表', 'export' => '导出']],
        '日志' => ['log' => ['index' => '查看日志', 'export' => '导出']],
        '定时任务' => ['cron' => ['index' => '查看', 'run' => '执行']],
        '员工' => ['staff' => ['index' => '查看', 'edit' => '添加/编辑', 'delete' => '删除', 'permissions' => '权限矩阵']],
        '自定义' => ['custom' => ['index' => '查看', 'edit' => '添加/编辑', 'delete' => '删除']],
    ];
}

function admin_breadcrumb(string $current = ''): array
{
    return $current === '' ? [] : [['title' => $current, 'url' => '']];
}


function arr_get($array, string $path, $default = null)
{
    if (!is_array($array)) return $default;
    foreach (explode('.', $path) as $key) {
        if (!is_array($array) || !array_key_exists($key, $array)) return $default;
        $array = $array[$key];
    }
    return $array;
}

function date_format_str(?string $date, string $format = 'Y-m-d'): string
{
    if (!$date) return '-';
    $ts = strtotime($date);
    return $ts ? date($format, $ts) : '-';
}

function option_label($options, $value): string
{
    if (!is_array($options)) return (string)$value;
    return (string)($options[$value] ?? $value);
}

/* ------------------------------------------------------------------
 * 插件扩展点
 * ------------------------------------------------------------------ */
function widget(string $id, array $context = []): string
{
    return Plugin::widget($id, $context);
}

/** 投递系统事件到通知插件；失败不会影响主流程 */
function notify_event(string $event, array $data = [], array $message = []): array
{
    if (!class_exists('\app\service\Notifications')) return [];
    try {
        return \app\service\Notifications::dispatch($event, $data, $message);
    } catch (\Throwable $e) {
        log_write('notification', $event . ': ' . $e->getMessage());
        return [];
    }
}

function plugin_assets(string $area = 'front', string $kind = 'css'): string
{
    $html = '';
    foreach (Plugin::assets($area) as $url) {
        if ($url === '') continue;
        $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));
        if ($kind === 'css' && $ext === 'css') {
            $html .= '<link rel="stylesheet" href="' . e($url) . '">' . "\n";
        } elseif ($kind === 'js' && $ext === 'js') {
            $html .= '<script src="' . e($url) . '"></script>' . "\n";
        }
    }
    return $html;
}

function setting(string $key, $default = null)
{
    return cfg($key, $default);
}

function format_date(?string $date, string $format = 'Y-m-d H:i'): string
{
    return date_format_str($date, $format);
}

/* ------------------------------------------------------------------
 * 自定义字段
 * ------------------------------------------------------------------ */
function custom_fields_html(string $entity, int $entityId, string $mode = 'admin'): string
{
    if (!class_exists('\app\service\CustomFields')) return '';
    try {
        return \app\service\CustomFields::render($entity, $entityId, $mode);
    } catch (\Throwable $e) {
        log_write('custom_field', $e->getMessage());
        return '';
    }
}

function custom_field_value(string $entity, int $entityId, string $name, $default = '')
{
    if (!class_exists('\app\service\CustomFields')) return $default;
    try {
        return \app\service\CustomFields::value($entity, $entityId, $name, $default);
    } catch (\Throwable $e) {
        return $default;
    }
}

function custom_fields_values(string $entity, int $entityId, string $mode = 'client'): string
{
    if (!class_exists('\app\service\CustomFields')) return '';
    try {
        return \app\service\CustomFields::renderValues($entity, $entityId, $mode);
    } catch (\Throwable $e) {
        return '';
    }
}

/* ------------------------------------------------------------------
 * 附件
 * ------------------------------------------------------------------ */
function attachment_url(string $path): string
{
    if ($path === '') return '';
    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) return $path;
    return Request::instance()->base() . '/public/' . ltrim($path, '/');
}

function attachment_name(string $path): string
{
    return basename($path);
}

/* ------------------------------------------------------------------
 * CSV 导出
 * ------------------------------------------------------------------ */
function csv_response(string $filename, array $headers, array $rows): \think\Response{
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, array_values($headers));
    foreach ($rows as $row) {
        $line = [];
        foreach (array_keys($headers) as $key) $line[] = is_array($row) ? ($row[$key] ?? '') : '';
        fputcsv($fh, $line);
    }
    rewind($fh);
    $content = stream_get_contents($fh) ?: '';
    fclose($fh);
    return \think\Response::download($content, $filename, 'text/csv; charset=utf-8');
}

/* ------------------------------------------------------------------
 * 权限辅助
 * ------------------------------------------------------------------ */
function permission_labels(): array
{
    $out = [];
    foreach (admin_permissions() as $group => $subs) {
        foreach ($subs as $prefix => $actions) {
            foreach ($actions as $action => $label) {
                $out[$prefix . '.' . $action] = $group . ' / ' . $label;
            }
        }
    }
    return $out;
}

function admin_can_any(array $permissions): bool
{
    foreach ($permissions as $perm) if (can($perm)) return true;
    return false;
}

/* ------------------------------------------------------------------
 * 图标（内联 SVG，无外部图标库与 CDN）
 * ------------------------------------------------------------------ */
function icon_paths(): array
{
    return [
        'grid' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'users' => '<path d="M16 19v-1.5a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4V19"/><circle cx="9" cy="7" r="3.2"/><path d="M22 19v-1.5a4 4 0 0 0-3-3.87"/><path d="M16.5 4.2a3.2 3.2 0 0 1 0 5.6"/>',
        'cart' => '<circle cx="9" cy="20" r="1.4"/><circle cx="18" cy="20" r="1.4"/><path d="M2.5 3h2.2l2.3 11.2a2 2 0 0 0 2 1.6h9.2a2 2 0 0 0 2-1.6L21.5 7H6"/>',
        'file' => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h4"/>',
        'globe' => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3a14 14 0 0 1 0 18a14 14 0 0 1 0-18"/>',
        'server' => '<rect x="3" y="4" width="18" height="6" rx="2"/><rect x="3" y="14" width="18" height="6" rx="2"/><path d="M7 7h.01M7 17h.01"/>',
        'chat' => '<path d="M21 12a8 8 0 0 1-8 8H7l-4 3v-6.5A8 8 0 0 1 11 4h2a8 8 0 0 1 8 8z"/><path d="M8.5 11h7M8.5 14.5h4"/>',
        'box' => '<path d="M21 8.5 12 3 3 8.5v7L12 21l9-5.5z"/><path d="M3.3 8.6 12 13.6l8.7-5"/><path d="M12 13.6V21"/>',
        'layers' => '<path d="m12 3 9 5-9 5-9-5 9-5z"/><path d="m3 13 9 5 9-5"/><path d="m3 17.5 9 5 9-5"/>',
        'cloud' => '<path d="M17.5 19a4.5 4.5 0 0 0 .4-8.97A6.5 6.5 0 0 0 5.2 11 3.8 3.8 0 0 0 6.5 19z"/>',
        'tag' => '<path d="M20.5 13.5 13.5 20.5a2 2 0 0 1-2.8 0L3 12.8V3h9.8l7.7 7.7a2 2 0 0 1 0 2.8z"/><circle cx="7.8" cy="7.8" r="1.3"/>',
        'percent' => '<path d="M19 5 5 19"/><circle cx="7.5" cy="7.5" r="2.5"/><circle cx="16.5" cy="16.5" r="2.5"/>',
        'cpu' => '<rect x="6" y="6" width="12" height="12" rx="2"/><rect x="9.5" y="9.5" width="5" height="5" rx="1"/><path d="M9 2v3M15 2v3M9 19v3M15 19v3M2 9h3M2 15h3M19 9h3M19 15h3"/>',
        'bell' => '<path d="M18 9a6 6 0 1 0-12 0c0 6-2 7-2 7h16s-2-1-2-7"/><path d="M10.5 20a2 2 0 0 0 3 0"/>',
        'book' => '<path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H20v16H6.5A2.5 2.5 0 0 0 4 21.5z"/><path d="M4 5.5v14"/>',
        'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/>',
        'plug' => '<path d="M9 3v6M15 3v6"/><path d="M6 9h12v3a6 6 0 0 1-12 0z"/><path d="M12 18v3"/>',
        'layout' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M9 9v11"/>',
        'shield' => '<path d="M12 3 5 6v6c0 4.5 3 7.6 7 9 4-1.4 7-4.5 7-9V6z"/>',
        'shield-check' => '<path d="M12 3 5 6v6c0 4.5 3 7.6 7 9 4-1.4 7-4.5 7-9V6z"/><path d="m9 12 2 2 4-4"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1A1.7 1.7 0 0 0 8.9 19a1.7 1.7 0 0 0-1.9.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.9 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1A1.7 1.7 0 0 0 5 8.9a1.7 1.7 0 0 0-.3-1.9l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.9.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.9-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.9V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'chart' => '<path d="M4 20V4"/><path d="M4 20h16"/><path d="M8 16v-4M12.5 16V8M17 16v-6"/>',
        'list' => '<path d="M8 6h13M8 12h13M8 18h13"/><path d="M3.5 6h.01M3.5 12h.01M3.5 18h.01"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.5 2"/>',
        'link' => '<path d="M10 13a5 5 0 0 0 7 0l2-2a5 5 0 0 0-7-7l-1 1"/><path d="M14 11a5 5 0 0 0-7 0l-2 2a5 5 0 0 0 7 7l1-1"/>',
        'idcard' => '<rect x="2.5" y="5" width="19" height="14" rx="2.5"/><circle cx="8" cy="11" r="2"/><path d="M5 16.5c.6-1.6 1.7-2.3 3-2.3s2.4.7 3 2.3"/><path d="M14.5 9.5h4M14.5 13h4M14.5 16.5h2.5"/>',
        'receipt' => '<path d="M5 3h14v18l-3-2-2 2-2-2-2 2-2-2-3 2z"/><path d="M8.5 8h7M8.5 12h7M8.5 16h4"/>',
        'wallet' => '<rect x="3" y="5.5" width="18" height="14" rx="2.5"/><path d="M3 10h18"/><circle cx="17" cy="15" r="1.2"/>',
        'database' => '<ellipse cx="12" cy="5.5" rx="8" ry="3"/><path d="M4 5.5v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/><path d="M4 11.5v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>',
        'terminal' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="m7 9 3 3-3 3M13 15h4"/>',
        'check' => '<path d="m5 12.5 4.5 4.5L19 7"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="m16.5 16.5 4 4"/>',
        'plus' => '<path d="M12 5v14M5 12h14"/>',
        'arrow-right' => '<path d="M4 12h15"/><path d="m13 6 6 6-6 6"/>',
        'external' => '<path d="M14 4h6v6"/><path d="M20 4 11 13"/><path d="M18 14v4a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4"/>',
    ];
}

function icon(string $name, int $size = 16, string $class = 'ico'): string
{
    $paths = icon_paths();
    $body = $paths[$name] ?? $paths['link'];
    return '<svg class="' . e($class) . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24"'
        . ' fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"'
        . ' aria-hidden="true">' . $body . '</svg>';
}

/* ------------------------------------------------------------------
 * 登录保护：按账户 + IP 统计失败次数，落库而不是只依赖 Session
 * ------------------------------------------------------------------ */
function login_attempt(string $scope, string $account, string $ip, bool $success): void
{
    $account = mb_substr(strtolower(trim($account)), 0, 150);
    try {
        Db::table('login_attempt')->insert([
            'scope' => $scope, 'account' => $account, 'ip' => $ip,
            'success' => $success ? 1 : 0, 'created_at' => now(),
        ]);
        if ($success) {
            Db::table('login_attempt')->where(['scope' => $scope, 'account' => $account])
                ->where('success', 0)->delete();
        }
    } catch (\Throwable $e) {
        log_write('auth', '登录记录写入失败: ' . $e->getMessage());
    }
}

/** @return array{blocked:bool,retry:int,count:int} */
function login_locked(string $scope, string $account, string $ip, int $max = 5, int $window = 900): array
{
    $max = max(3, $max);
    $since = date('Y-m-d H:i:s', time() - $window);
    try {
        $row = Db::first(
            'SELECT COUNT(*) AS c, MAX(created_at) AS last FROM ' . Db::prefix() . 'login_attempt'
            . ' WHERE scope = ? AND success = 0 AND created_at >= ? AND (account = ? OR ip = ?)',
            [$scope, $since, mb_substr(strtolower(trim($account)), 0, 150), $ip]
        );
    } catch (\Throwable $e) {
        return ['blocked' => false, 'retry' => 0, 'count' => 0];
    }
    $count = (int)($row['c'] ?? 0);
    $last = (string)($row['last'] ?? '');
    $retry = $last !== '' ? max(0, strtotime($last) + $window - time()) : 0;
    return ['blocked' => $count >= $max && $retry > 0, 'retry' => $retry, 'count' => $count];
}

/** 可用信用额度（授信额度 - 已占用） */
function credit_available(?array $user = null): float
{
    $user = $user ?? current_user();
    if (!$user) return 0.0;
    return round((float)($user['credit_limit'] ?? 0) - max(0.0, -(float)($user['balance'] ?? 0)), 2);
}
