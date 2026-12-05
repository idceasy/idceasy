<?php
/**
 * 实名认证：提交、审核、状态与合规前置校验
 */
namespace app\service;

use think\Db;
use think\Plugin;

class Verification
{
    public const STATUS_NONE = 'none';
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_EXPIRED = 'expired';

    public static function labels(): array
    {
        return [
            self::STATUS_NONE => '未认证',
            self::STATUS_PENDING => '审核中',
            self::STATUS_APPROVED => '已认证',
            self::STATUS_REJECTED => '未通过',
            self::STATUS_EXPIRED => '已过期',
        ];
    }

    public static function label(?string $status): string
    {
        return self::labels()[$status ?? self::STATUS_NONE] ?? (string)$status;
    }

    public static function enabled(): bool
    {
        return (string)cfg('verify_enabled', '0') === '1';
    }

    public static function driverOptions(): array
    {
        $out = [];
        foreach (Plugin::discover('verification') as $id => $info) {
            $out[$id] = (string)($info['title'] ?? $id);
        }
        return $out;
    }

    public static function driverId(): string
    {
        $id = (string)cfg('verify_driver', 'manual');
        if ($id === '' || Plugin::info('verification', $id) === null) $id = 'manual';
        return $id;
    }

    public static function driverInstance()
    {
        $id = self::driverId();
        return Plugin::make('verification', $id, Plugin::config('verification', $id));
    }

    /** 某个业务场景是否需要已实名 */
    public static function requiredFor(string $scene): bool
    {
        if (!self::enabled()) return false;
        $key = $scene === 'domain' ? 'verify_require_domain' : 'verify_require_order';
        return (string)cfg($key, '0') === '1';
    }

    public static function isVerified(?array $user): bool
    {
        if (!$user) return false;
        if ((string)($user['verify_status'] ?? self::STATUS_NONE) !== self::STATUS_APPROVED) return false;
        $expire = (string)($user['verify_expires_at'] ?? '');
        return $expire === '' || strtotime($expire) > time();
    }

    public static function statusOf(?array $user): string
    {
        if (!$user) return self::STATUS_NONE;
        $status = (string)($user['verify_status'] ?? self::STATUS_NONE);
        if ($status === self::STATUS_APPROVED) {
            $expire = (string)($user['verify_expires_at'] ?? '');
            if ($expire !== '' && strtotime($expire) <= time()) return self::STATUS_EXPIRED;
        }
        return $status === '' ? self::STATUS_NONE : $status;
    }

    /** 返回空字符串表示放行，否则返回给用户看的提示 */
    public static function guard(string $scene = 'order', ?array $user = null): string
    {
        if (!self::requiredFor($scene)) return '';
        $user = $user ?? current_user();
        if (!$user) return '请先登录后再继续';
        if (self::isVerified($user)) return '';
        $status = self::statusOf($user);
        $tip = [
            self::STATUS_PENDING => '实名资料正在审核中，审核通过后即可继续',
            self::STATUS_REJECTED => '实名认证未通过，请修改资料后重新提交',
            self::STATUS_EXPIRED => '实名认证已过期，请重新提交',
        ][$status] ?? '根据实名制要求，购买服务与注册域名前需完成实名认证';
        return $tip;
    }

    public static function latest(int $userId): ?array
    {
        return Db::table('verification')->where('user_id', $userId)->order('id', 'desc')->find();
    }

    public static function find(int $id): ?array
    {
        return Db::table('verification')->where('id', $id)->find();
    }

    public static function maskName(?string $name): string
    {
        $name = trim((string)$name);
        if ($name === '') return '';
        $len = mb_strlen($name);
        if ($len <= 1) return $name;
        if ($len === 2) return mb_substr($name, 0, 1) . '*';
        return mb_substr($name, 0, 1) . str_repeat('*', min(3, $len - 2)) . mb_substr($name, -1);
    }

    public static function maskCompany(?string $name): string
    {
        $name = trim((string)$name);
        $len = mb_strlen($name);
        if ($len <= 4) return $name;
        return mb_substr($name, 0, 4) . '****' . mb_substr($name, -2);
    }

    public static function maskId(?string $id): string
    {
        $id = trim((string)$id);
        $len = strlen($id);
        if ($len <= 4) return $id === '' ? '' : str_repeat('*', $len);
        if ($len <= 8) return substr($id, 0, 2) . str_repeat('*', $len - 4) . substr($id, -2);
        return substr($id, 0, 3) . str_repeat('*', max(4, $len - 7)) . substr($id, -4);
    }

    public static function idNumber(array $record): string
    {
        return decrypt_str((string)($record['id_number'] ?? ''));
    }

    /**
     * 提交实名资料
     * @param array $post 表单
     * @param array $files ['id_front'=>$_FILES项, 'id_back'=>..., 'license_img'=>...]
     */
    public static function submit(int $userId, array $post, array $files = []): array
    {
        $user = Db::table('user')->where('id', $userId)->find();
        if (!$user) return ['ok' => false, 'error' => '账户不存在'];
        if (!self::enabled()) return ['ok' => false, 'error' => '站点未开启实名认证'];

        $type = (string)($post['type'] ?? 'personal') === 'company' ? 'company' : 'personal';
        if ($type === 'company' && (string)cfg('verify_allow_company', '1') !== '1') {
            return ['ok' => false, 'error' => '当前仅支持个人实名认证'];
        }
        $realName = self::clean($post['real_name'] ?? '', 60);
        $idNumber = strtoupper(preg_replace('/\s+/', '', (string)($post['id_number'] ?? '')));
        $phone = self::clean($post['contact_phone'] ?? '', 40);
        if ($realName === '' || mb_strlen($realName) < 2) return ['ok' => false, 'error' => '请填写证件上的真实姓名'];
        if (strlen($idNumber) < 6 || strlen($idNumber) > 40) return ['ok' => false, 'error' => '请填写正确的证件号码'];
        if (!preg_match('/^[0-9A-Za-z\-]+$/', $idNumber)) return ['ok' => false, 'error' => '证件号码只能包含字母、数字和短横线'];
        if ($phone !== '' && !preg_match('/^[0-9+\-\s]{6,20}$/', $phone)) return ['ok' => false, 'error' => '联系电话格式不正确'];

        $companyName = '';
        $licenseNo = '';
        if ($type === 'company') {
            $companyName = self::clean($post['company_name'] ?? '', 140);
            $licenseNo = strtoupper(self::clean($post['license_no'] ?? '', 60));
            if (mb_strlen($companyName) < 4) return ['ok' => false, 'error' => '请填写完整的企业名称'];
            if ($licenseNo === '') return ['ok' => false, 'error' => '请填写统一社会信用代码'];
            if (!preg_match('/^[0-9A-Z]{18}$/', $licenseNo)) {
                return ['ok' => false, 'error' => '统一社会信用代码应为 18 位数字或大写字母'];
            }
        }

        $existing = Db::table('verification')->where('user_id', $userId)->where('status', self::STATUS_PENDING)->find();
        if ($existing) return ['ok' => false, 'error' => '已有一份资料在审核中，请耐心等待审核结果'];

        $paths = ['id_front' => '', 'id_back' => '', 'license_img' => ''];
        foreach ($paths as $key => $_) {
            $upload = Upload::kyc($files[$key] ?? null, $key);
            if (empty($upload['ok'])) return $upload;
            $paths[$key] = (string)($upload['path'] ?? '');
        }
        if ($paths['id_front'] === '') return ['ok' => false, 'error' => '请上传证件正面照片'];
        if ($type === 'personal' && $paths['id_back'] === '') return ['ok' => false, 'error' => '请上传证件反面照片'];

        $record = [
            'user_id' => $userId,
            'type' => $type,
            'real_name' => $realName,
            'id_type' => $type === 'company' ? 'license' : 'idcard',
            'id_number' => encrypt_str($idNumber),
            'id_front' => $paths['id_front'],
            'id_back' => $paths['id_back'],
            'company_name' => $companyName,
            'license_no' => $licenseNo,
            'license_img' => $paths['license_img'],
            'contact_name' => self::clean($post['contact_name'] ?? $realName, 60),
            'contact_phone' => $phone !== '' ? $phone : (string)($user['phone'] ?? ''),
            'driver' => self::driverId(),
            'status' => self::STATUS_PENDING,
            'ref' => '',
            'message' => '',
            'result' => '',
            'reviewed_by' => 0,
            'reviewed_at' => null,
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        $id = Db::table('verification')->insert($record);
        self::log($id, $userId, 'submitted', ['type' => $type, 'driver' => $record['driver']]);

        $status = self::STATUS_PENDING;
        $message = '资料已提交，等待审核';
        $ref = '';
        try {
            $driver = self::driverInstance();
            $result = $driver->submit([
                'type' => $type,
                'real_name' => $realName,
                'id_type' => $record['id_type'],
                'id_number' => $idNumber,
                'company_name' => $companyName,
                'license_no' => $licenseNo,
                'contact_name' => $record['contact_name'],
                'contact_phone' => $record['contact_phone'],
                'user_id' => $userId,
            ], $paths);
            if (!empty($result['ok'])) {
                $status = in_array($result['status'] ?? '', [self::STATUS_APPROVED, self::STATUS_REJECTED], true)
                    ? (string)$result['status'] : self::STATUS_PENDING;
                $message = (string)($result['message'] ?? $message);
                $ref = (string)($result['ref'] ?? '');
                $expireDays = (int)cfg('verify_expire_days', 0);
                $update = [
                    'status' => $status, 'message' => mb_substr($message, 0, 250), 'ref' => mb_substr($ref, 0, 150),
                    'result' => json_encode($result['result'] ?? $result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'updated_at' => now(),
                ];
                if ($status === self::STATUS_APPROVED) {
                    $update['reviewed_at'] = now();
                    if ($expireDays > 0) $update['expires_at'] = date('Y-m-d H:i:s', strtotime('+' . $expireDays . ' days'));
                }
                Db::table('verification')->where('id', $id)->update($update);
            } else {
                $message = '资料已保存，自动核验暂不可用，已转人工审核';
                Db::table('verification')->where('id', $id)->update(['message' => $message, 'updated_at' => now()]);
                log_write('verification', '渠道调用失败 #' . $id . ': ' . ($result['error'] ?? ''));
            }
        } catch (\Throwable $e) {
            log_write('verification', '渠道异常 #' . $id . ': ' . $e->getMessage());
            $message = '资料已保存，等待人工审核';
        }

        self::syncUser($userId);
        hook('user.verify_submitted', ['user_id' => $userId, 'verification_id' => $id, 'status' => $status]);
        try {
            notify_event('user.verify_submitted', ['user_id' => $userId, 'verification_id' => $id, 'status' => $status], [
                'title' => '实名认证待审核',
                'content' => $user['email'] . ' 提交了' . ($type === 'company' ? '企业' : '个人') . '实名认证，状态：' . self::label($status),
                'url' => abs_url('/admin/verification/' . $id),
                'admin' => true,
                'user' => $user,
            ]);
        } catch (\Throwable $e) {
        }
        if ($status === self::STATUS_REJECTED) {
            return ['ok' => false, 'error' => $message !== '' ? $message : '实名信息未通过核验'];
        }
        return ['ok' => true, 'status' => $status, 'message' => $message, 'id' => $id];
    }

    /** 后台审核通过 */
    public static function approve(int $id, int $adminId, string $message = ''): array
    {
        $record = self::find($id);
        if (!$record) return ['ok' => false, 'error' => '记录不存在'];
        if ((string)$record['status'] === self::STATUS_APPROVED) return ['ok' => true, 'message' => '已是认证通过状态'];
        $expireDays = (int)cfg('verify_expire_days', 0);
        Db::table('verification')->where('id', $id)->update([
            'status' => self::STATUS_APPROVED,
            'message' => mb_substr($message !== '' ? $message : '审核通过', 0, 250),
            'reviewed_by' => $adminId,
            'reviewed_at' => now(),
            'expires_at' => $expireDays > 0 ? date('Y-m-d H:i:s', strtotime('+' . $expireDays . ' days')) : null,
            'updated_at' => now(),
        ]);
        self::log($id, (int)$record['user_id'], 'approved', ['admin_id' => $adminId, 'message' => $message]);
        self::syncUser((int)$record['user_id']);
        hook('user.verified', ['user_id' => (int)$record['user_id'], 'verification_id' => $id]);
        self::notifyUser((int)$record['user_id'], true, $message !== '' ? $message : '审核通过');
        return ['ok' => true, 'message' => '已通过实名认证'];
    }

    /** 后台驳回 */
    public static function reject(int $id, int $adminId, string $message): array
    {
        $record = self::find($id);
        if (!$record) return ['ok' => false, 'error' => '记录不存在'];
        $message = trim($message);
        if ($message === '') return ['ok' => false, 'error' => '请填写驳回原因'];
        Db::table('verification')->where('id', $id)->update([
            'status' => self::STATUS_REJECTED,
            'message' => mb_substr($message, 0, 250),
            'reviewed_by' => $adminId,
            'reviewed_at' => now(),
            'updated_at' => now(),
        ]);
        self::log($id, (int)$record['user_id'], 'rejected', ['admin_id' => $adminId, 'message' => $message]);
        self::syncUser((int)$record['user_id']);
        hook('user.verify_rejected', ['user_id' => (int)$record['user_id'], 'verification_id' => $id, 'reason' => $message]);
        self::notifyUser((int)$record['user_id'], false, $message);
        return ['ok' => true, 'message' => '已驳回该实名申请'];
    }

    /** 根据最新一条记录刷新用户实名状态 */
    public static function syncUser(int $userId): void
    {
        $latest = self::latest($userId);
        if (!$latest) {
            Db::table('user')->where('id', $userId)->update([
                'verify_status' => self::STATUS_NONE, 'verify_type' => '', 'verify_name' => '',
                'verify_at' => null, 'verify_expires_at' => null, 'updated_at' => now(),
            ]);
            return;
        }
        $status = (string)$latest['status'];
        if ($status === self::STATUS_APPROVED) {
            $expire = (string)($latest['expires_at'] ?? '');
            if ($expire !== '' && strtotime($expire) <= time()) $status = self::STATUS_EXPIRED;
            Db::table('user')->where('id', $userId)->update([
                'verify_status' => $status,
                'verify_type' => (string)$latest['type'],
                'verify_name' => (string)($latest['type'] === 'company' ? $latest['company_name'] : $latest['real_name']),
                'verify_at' => (string)$latest['reviewed_at'],
                'verify_expires_at' => $expire !== '' ? $expire : null,
                'updated_at' => now(),
            ]);
            return;
        }
        Db::table('user')->where('id', $userId)->update([
            'verify_status' => $status,
            'verify_type' => (string)$latest['type'],
            'verify_name' => (string)($latest['type'] === 'company' ? $latest['company_name'] : $latest['real_name']),
            'verify_at' => $status === self::STATUS_REJECTED ? (string)$latest['reviewed_at'] : null,
            'verify_expires_at' => null,
            'updated_at' => now(),
        ]);
    }

    /** 定时任务：处理到期实名 */
    public static function expireOutdated(): int
    {
        $now = now();
        $rows = Db::table('user')->where('verify_status', self::STATUS_APPROVED)
            ->whereNotNull('verify_expires_at')->whereRaw('verify_expires_at <= ?', [$now])->limit(500)->select();
        foreach ($rows as $row) {
            Db::table('user')->where('id', $row['id'])->update([
                'verify_status' => self::STATUS_EXPIRED, 'updated_at' => now(),
            ]);
            $latest = self::latest((int)$row['id']);
            if ($latest) {
                Db::table('verification')->where('id', $latest['id'])->update([
                    'status' => self::STATUS_EXPIRED, 'updated_at' => now(),
                ]);
                self::log((int)$latest['id'], (int)$row['id'], 'expired', ['at' => $now]);
            }
            hook('user.verify_expired', ['user_id' => (int)$row['id']]);
        }
        return count($rows);
    }

    protected static function notifyUser(int $userId, bool $approved, string $message): void
    {
        try {
            $user = Db::table('user')->where('id', $userId)->find();
            if (!$user || !$user['email']) return;
            $name = e($user['name'] ?: $user['email']);
            $url = abs_url('/user/verify');
            $subject = $approved ? '实名认证已通过' : '实名认证未通过';
            $body = $approved
                ? '<p>您好 ' . $name . '，</p><p>您的实名认证已审核通过，现在可以正常购买服务与注册域名。</p><p><a href="' . $url . '">查看认证信息</a></p>'
                : '<p>您好 ' . $name . '，</p><p>您的实名认证未通过，原因：' . e($message) . '</p><p>请修改资料后重新提交：<a href="' . $url . '">' . $url . '</a></p>';
            Mailer::send((string)$user['email'], $subject, $body);
        } catch (\Throwable $e) {
            log_write('verification', '实名结果通知失败 #' . $userId . ': ' . $e->getMessage());
        }
    }

    public static function log(int $verificationId, int $userId, string $action, array $detail = []): void
    {
        try {
            Db::table('verification_log')->insert([
                'verification_id' => $verificationId,
                'user_id' => $userId,
                'action' => $action,
                'detail' => json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'admin_id' => (int)(current_admin()['id'] ?? 0),
                'ip' => client_ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            log_write('verification', '写入日志失败: ' . $e->getMessage());
        }
    }

    protected static function clean($value, int $max): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string)$value));
        return mb_substr($value, 0, $max);
    }
}
