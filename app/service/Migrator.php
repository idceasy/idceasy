<?php
/**
 * 数据库升级器（幂等）
 *
 * 从 1.x 升级到 2.x 时执行；也可以重复执行，不会破坏数据。
 * 入口：/upgrade.php（需管理员登录或 CLI）。
 */
namespace app\service;

use think\Db;

class Migrator
{
    public const VERSION = '3.0.0';

    public static function currentVersion(): string
    {
        return (string)cfg('schema_version', '1.0.0');
    }

    public static function needed(): bool
    {
        try {
            return version_compare(self::currentVersion(), self::VERSION, '<');
        } catch (\Throwable $e) {
            return true;
        }
    }

    public static function pending(): array
    {
        $pending = [];
        foreach (self::tables() as $table => $sql) {
            if (!self::tableExists($table)) $pending[] = '创建表 ' . $table;
        }
        foreach (self::columns() as $table => $columns) {
            if (!self::tableExists($table)) continue;
            foreach ($columns as $column => $definition) {
                if (!self::columnExists($table, $column)) $pending[] = '添加字段 ' . $table . '.' . $column;
            }
        }
        if (version_compare(self::currentVersion(), self::VERSION, '<')) {
            $pending[] = '写入版本号 ' . self::VERSION;
        }
        return $pending;
    }

    public static function run(): array
    {
        $log = [];
        foreach (self::tables() as $table => $sql) {
            if (!self::tableExists($table)) {
                Db::pdo()->exec($sql);
                $log[] = '已创建表 ' . $table;
            }
        }
        foreach (self::columns() as $table => $columns) {
            if (!self::tableExists($table)) continue;
            foreach ($columns as $column => $definition) {
                if (!self::columnExists($table, $column)) {
                    Db::pdo()->exec('ALTER TABLE `' . Db::prefix() . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
                    $log[] = '已添加字段 ' . $table . '.' . $column;
                }
            }
        }
        foreach (self::configDefaults() as $key => $value) {
            $exists = Db::table('config')->where('k', $key)->exists();
            if (!$exists) {
                Db::table('config')->insert(['k' => $key, 'v' => (string)$value]);
                $log[] = '写入配置 ' . $key;
            }
        }
        // 兼容 1.x：历史订单项默认标记为已完成，避免升级后重复开通/续费
        if (self::tableExists('order_item') && self::columnExists('order_item', 'status')) {
            $n = Db::execute('UPDATE `' . Db::prefix() . 'order_item` oi JOIN `' . Db::prefix() . 'order` o ON o.id = oi.order_id'
                . " SET oi.status = 'active' WHERE oi.status = 'pending' AND (oi.host_id > 0 OR oi.domain_id > 0 OR o.status IN ('active','completed'))");
            if ($n > 0) $log[] = '标记历史订单项为已完成：' . $n . ' 条';
        }
        cfg_set('schema_version', self::VERSION);
        $log[] = '版本号更新为 ' . self::VERSION;
        return ['ok' => true, 'log' => $log];
    }

    public static function tableExists(string $table): bool
    {
        try {
            $row = Db::first(
                'SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                [Db::prefix() . $table]
            );
            return (int)($row['c'] ?? 0) > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function columnExists(string $table, string $column): bool
    {
        try {
            $row = Db::first(
                'SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                [Db::prefix() . $table, $column]
            );
            return (int)($row['c'] ?? 0) > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function columns(): array
    {
        return [
            'admin' => [
                'totp_secret' => "varchar(64) DEFAULT ''",
                'totp_enabled' => 'tinyint NOT NULL DEFAULT 0',
            ],
            'user' => [
                'totp_secret' => "varchar(64) DEFAULT ''",
                'totp_enabled' => 'tinyint NOT NULL DEFAULT 0',
                'verify_status' => "varchar(20) NOT NULL DEFAULT 'none'",
                'verify_type' => "varchar(20) NOT NULL DEFAULT ''",
                'verify_name' => "varchar(120) NOT NULL DEFAULT ''",
                'verify_at' => 'datetime DEFAULT NULL',
                'verify_expires_at' => 'datetime DEFAULT NULL',
            ],
            'host' => [
                'auto_renew' => 'tinyint NOT NULL DEFAULT 1',
                'cancel_at' => 'datetime DEFAULT NULL',
                'cancel_reason' => "varchar(255) DEFAULT ''",
            ],
            'order_item' => [
                'status' => "varchar(20) NOT NULL DEFAULT 'pending'",
            ],
            'ticket_reply' => [
                'is_internal' => 'tinyint NOT NULL DEFAULT 0',
            ],
            'plugin' => [
                'bundle' => "varchar(30) NOT NULL DEFAULT ''",
            ],
        ];
    }

    public static function configDefaults(): array
    {
        return [
            'site_logo' => '', 'custom_css' => '', 'custom_js' => '', 'front_notice' => '', 'nav_custom' => '',
            'ticket_attachment_enabled' => '1', 'ticket_attachment_max' => '5', 'ticket_attachment_size' => '5',
            'password_min_length' => '8', 'api_rate_limit' => '120',
            'login_max_attempts' => '5', 'login_lock_minutes' => '15',
            'supplier_default_markup' => '20', 'supplier_auto_price' => '1',
            'notify_events' => 'order.paid,ticket.created,host.provisioned',
            'verify_enabled' => '0', 'verify_driver' => 'manual',
            'verify_require_order' => '0', 'verify_require_domain' => '0',
            'verify_allow_company' => '1', 'verify_expire_days' => '0', 'verify_max_size' => '5',
            'invoice_company' => '', 'invoice_tax_no' => '', 'invoice_note' => '',
        ];
    }

    public static function tables(): array
    {
        $p = Db::prefix();
        $suffix = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        return [
            'supplier' => "CREATE TABLE IF NOT EXISTS `{$p}supplier` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `name` varchar(80) NOT NULL,
                `driver` varchar(20) NOT NULL DEFAULT 'whmcs',
                `api_url` varchar(255) NOT NULL DEFAULT '',
                `identifier` varchar(120) DEFAULT '',
                `secret` varchar(255) DEFAULT '',
                `api_key` varchar(255) DEFAULT '',
                `currency` varchar(10) DEFAULT 'CNY',
                `markup` decimal(8,2) NOT NULL DEFAULT 20.00,
                `auto_price` tinyint NOT NULL DEFAULT 1,
                `auto_sync` tinyint NOT NULL DEFAULT 0,
                `status` tinyint NOT NULL DEFAULT 1,
                `product_group_id` int unsigned NOT NULL DEFAULT 0,
                `server_group_id` int unsigned NOT NULL DEFAULT 0,
                `server_id` int unsigned NOT NULL DEFAULT 0,
                `config` mediumtext,
                `last_sync_at` datetime DEFAULT NULL,
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), KEY `idx_supplier_status` (`status`)
            ){$suffix}",
            'supplier_product' => "CREATE TABLE IF NOT EXISTS `{$p}supplier_product` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `supplier_id` int unsigned NOT NULL,
                `product_id` int unsigned NOT NULL DEFAULT 0,
                `remote_id` varchar(120) NOT NULL,
                `remote_type` varchar(30) DEFAULT 'host',
                `name` varchar(160) DEFAULT '',
                `remote_data` longtext,
                `cost` text,
                `currency` varchar(10) DEFAULT 'CNY',
                `markup` decimal(8,2) NOT NULL DEFAULT 0.00,
                `auto_price` tinyint NOT NULL DEFAULT 1,
                `status` tinyint NOT NULL DEFAULT 1,
                `synced_at` datetime DEFAULT NULL,
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `uk_supplier_remote` (`supplier_id`,`remote_id`),
                KEY `idx_supplier_product` (`product_id`)
            ){$suffix}",
            'supplier_service' => "CREATE TABLE IF NOT EXISTS `{$p}supplier_service` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `supplier_id` int unsigned NOT NULL,
                `host_id` int unsigned NOT NULL,
                `remote_id` varchar(120) DEFAULT '',
                `remote_data` longtext,
                `remote_status` varchar(30) DEFAULT '',
                `expires_at` datetime DEFAULT NULL,
                `last_sync_at` datetime DEFAULT NULL,
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `uk_supplier_host` (`supplier_id`,`host_id`),
                KEY `idx_supplier_service_host` (`host_id`), KEY `idx_supplier_service_remote` (`remote_id`)
            ){$suffix}",
            'supplier_log' => "CREATE TABLE IF NOT EXISTS `{$p}supplier_log` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `supplier_id` int unsigned NOT NULL DEFAULT 0,
                `action` varchar(60) DEFAULT '',
                `status` varchar(20) DEFAULT 'success',
                `request` mediumtext,
                `response` mediumtext,
                `message` varchar(255) DEFAULT '',
                `created_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), KEY `idx_supplier_log` (`supplier_id`,`created_at`)
            ){$suffix}",
            'custom_field' => "CREATE TABLE IF NOT EXISTS `{$p}custom_field` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `entity` varchar(20) NOT NULL DEFAULT 'client',
                `name` varchar(60) NOT NULL,
                `label` varchar(120) NOT NULL,
                `type` varchar(20) NOT NULL DEFAULT 'text',
                `options` text,
                `default_value` varchar(255) DEFAULT '',
                `required` tinyint NOT NULL DEFAULT 0,
                `active` tinyint NOT NULL DEFAULT 1,
                `show_client` tinyint NOT NULL DEFAULT 1,
                `show_admin` tinyint NOT NULL DEFAULT 1,
                `help` varchar(255) DEFAULT '',
                `sort` int NOT NULL DEFAULT 0,
                `created_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `uk_custom_entity_name` (`entity`,`name`),
                KEY `idx_custom_entity` (`entity`,`sort`)
            ){$suffix}",
            'custom_value' => "CREATE TABLE IF NOT EXISTS `{$p}custom_value` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `field_id` int unsigned NOT NULL,
                `entity` varchar(20) NOT NULL DEFAULT '',
                `entity_id` int unsigned NOT NULL DEFAULT 0,
                `value` text,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `uk_custom_value` (`field_id`,`entity_id`),
                KEY `idx_custom_value_entity` (`entity`,`entity_id`)
            ){$suffix}",
            'admin_menu' => "CREATE TABLE IF NOT EXISTS `{$p}admin_menu` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `group_title` varchar(60) NOT NULL DEFAULT '自定义',
                `title` varchar(80) NOT NULL,
                `url` varchar(255) NOT NULL DEFAULT '',
                `perm` varchar(80) NOT NULL DEFAULT '*',
                `icon` varchar(30) DEFAULT 'link',
                `target` varchar(20) DEFAULT '',
                `sort` int NOT NULL DEFAULT 0,
                `status` tinyint NOT NULL DEFAULT 1,
                `created_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`)
            ){$suffix}",
            'notification_log' => "CREATE TABLE IF NOT EXISTS `{$p}notification_log` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `channel` varchar(60) DEFAULT '',
                `event` varchar(60) DEFAULT '',
                `target` varchar(255) DEFAULT '',
                `status` varchar(20) DEFAULT 'success',
                `message` text,
                `created_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), KEY `idx_notification_event` (`event`,`created_at`)
            ){$suffix}",
            'verification' => "CREATE TABLE IF NOT EXISTS `{$p}verification` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `type` varchar(20) NOT NULL DEFAULT 'personal',
                `real_name` varchar(80) NOT NULL DEFAULT '',
                `id_type` varchar(20) NOT NULL DEFAULT 'idcard',
                `id_number` varchar(255) NOT NULL DEFAULT '',
                `id_front` varchar(255) DEFAULT '',
                `id_back` varchar(255) DEFAULT '',
                `company_name` varchar(160) DEFAULT '',
                `license_no` varchar(80) DEFAULT '',
                `license_img` varchar(255) DEFAULT '',
                `contact_name` varchar(80) DEFAULT '',
                `contact_phone` varchar(40) DEFAULT '',
                `driver` varchar(40) NOT NULL DEFAULT 'manual',
                `status` varchar(20) NOT NULL DEFAULT 'pending',
                `ref` varchar(160) DEFAULT '',
                `message` varchar(255) DEFAULT '',
                `result` mediumtext,
                `reviewed_by` int unsigned DEFAULT 0,
                `reviewed_at` datetime DEFAULT NULL,
                `expires_at` datetime DEFAULT NULL,
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), KEY `idx_verification_user` (`user_id`),
                KEY `idx_verification_status` (`status`,`created_at`)
            ){$suffix}",
            'verification_log' => "CREATE TABLE IF NOT EXISTS `{$p}verification_log` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `verification_id` int unsigned NOT NULL DEFAULT 0,
                `user_id` int unsigned NOT NULL DEFAULT 0,
                `action` varchar(40) NOT NULL DEFAULT '',
                `detail` text,
                `admin_id` int unsigned NOT NULL DEFAULT 0,
                `ip` varchar(45) DEFAULT '',
                `created_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), KEY `idx_vlog_record` (`verification_id`,`id`),
                KEY `idx_vlog_user` (`user_id`)
            ){$suffix}",
            'invoice_request' => "CREATE TABLE IF NOT EXISTS `{$p}invoice_request` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `user_id` int unsigned NOT NULL,
                `invoice_ids` varchar(500) NOT NULL DEFAULT '',
                `amount` decimal(12,2) NOT NULL DEFAULT 0.00,
                `title_type` varchar(20) NOT NULL DEFAULT 'personal',
                `title` varchar(160) NOT NULL DEFAULT '',
                `tax_no` varchar(60) DEFAULT '',
                `bank_name` varchar(160) DEFAULT '',
                `bank_account` varchar(80) DEFAULT '',
                `address` varchar(255) DEFAULT '',
                `phone` varchar(40) DEFAULT '',
                `email` varchar(120) DEFAULT '',
                `remark` varchar(255) DEFAULT '',
                `status` varchar(20) NOT NULL DEFAULT 'pending',
                `invoice_no` varchar(80) DEFAULT '',
                `reply` varchar(255) DEFAULT '',
                `admin_id` int unsigned DEFAULT 0,
                `issued_at` datetime DEFAULT NULL,
                `created_at` datetime DEFAULT NULL,
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), KEY `idx_invreq_user` (`user_id`),
                KEY `idx_invreq_status` (`status`,`created_at`)
            ){$suffix}",
            'login_attempt' => "CREATE TABLE IF NOT EXISTS `{$p}login_attempt` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `scope` varchar(20) NOT NULL DEFAULT 'user',
                `account` varchar(160) NOT NULL DEFAULT '',
                `ip` varchar(45) NOT NULL DEFAULT '',
                `success` tinyint NOT NULL DEFAULT 0,
                `created_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), KEY `idx_login_lookup` (`scope`,`account`,`created_at`),
                KEY `idx_login_ip` (`ip`,`created_at`)
            ){$suffix}",
        ];
    }
}
