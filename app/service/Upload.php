<?php
/**
 * 文件上传（工单附件等）
 */
namespace app\service;

class Upload
{
    public const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    public const FILE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'log', 'zip', 'rar', '7z', 'doc', 'docx', 'xls', 'xlsx', 'csv'];
    public const MIME = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'application/zip' => 'zip',
        'application/x-rar-compressed' => 'rar', 'application/x-7z-compressed' => '7z',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'text/csv' => 'csv', 'application/octet-stream' => '',
    ];

    /**
     * @return array{ok:bool,path?:string,name?:string,error?:string}
     */
    public static function ticket(?array $file): array
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['ok' => true, 'path' => '', 'name' => ''];
        }
        if ((string)cfg('ticket_attachment_enabled', '1') !== '1') return ['ok' => false, 'error' => '工单附件已关闭'];
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => '上传失败，错误码 ' . $file['error']];
        $maxMb = max(1, (int)cfg('ticket_attachment_size', 5));
        if (($file['size'] ?? 0) > $maxMb * 1024 * 1024) return ['ok' => false, 'error' => '附件不能超过 ' . $maxMb . 'MB'];
        $original = (string)($file['name'] ?? 'file');
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $mime = '';
        if (function_exists('finfo_open')) {
            $fi = finfo_open(FILEINFO_MIME_TYPE);
            if ($fi) {
                $mime = (string)finfo_file($fi, $file['tmp_name']);
                finfo_close($fi);
            }
        }
        if ($mime !== '' && isset(self::MIME[$mime]) && self::MIME[$mime] !== '') $ext = self::MIME[$mime];
        if (!in_array($ext, self::FILE_EXT, true)) return ['ok' => false, 'error' => '不支持的文件类型：' . $ext];
        $dir = BASE_PATH . '/public/uploads/tickets/' . date('Ym');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return ['ok' => false, 'error' => '无法创建上传目录'];
        $name = date('Ym') . '/' . bin2hex(random_bytes(12)) . '.' . $ext;
        $target = BASE_PATH . '/public/uploads/tickets/' . $name;
        if (!@move_uploaded_file($file['tmp_name'], $target)) return ['ok' => false, 'error' => '无法保存附件'];
        return ['ok' => true, 'path' => 'uploads/tickets/' . $name, 'name' => mb_substr($original, 0, 120)];
    }

    /**
     * 实名认证证件照片（仅图片，且必须能被解析为图片）
     * 存放在 data/uploads/kyc（Web 不可直接访问），由后台鉴权路由读取。
     */
    public static function kyc(?array $file, string $kind = ''): array
    {
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['ok' => true, 'path' => ''];
        }
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) return ['ok' => false, 'error' => '上传失败，错误码 ' . $file['error']];
        $maxMb = max(1, (int)cfg('verify_max_size', 5));
        if (($file['size'] ?? 0) > $maxMb * 1024 * 1024) return ['ok' => false, 'error' => '图片不能超过 ' . $maxMb . 'MB'];
        if (($file['size'] ?? 0) < 1024) return ['ok' => false, 'error' => '图片文件无效'];
        $info = @getimagesize((string)$file['tmp_name']);
        if (!$info) return ['ok' => false, 'error' => '请上传 JPG / PNG / WebP 格式的图片'];
        $mime = strtolower((string)($info['mime'] ?? ''));
        $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        if (!isset($map[$mime])) return ['ok' => false, 'error' => '仅支持 JPG / PNG / WebP 图片'];
        $ext = $map[$mime];
        $dir = DATA_PATH . '/uploads/kyc/' . date('Ym');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return ['ok' => false, 'error' => '无法创建上传目录'];
        $name = date('Ym') . '/' . preg_replace('/[^a-z0-9_]/', '', $kind) . '-' . bin2hex(random_bytes(10)) . '.' . $ext;
        $target = DATA_PATH . '/uploads/kyc/' . $name;
        if (!@move_uploaded_file((string)$file['tmp_name'], $target)) {
            return ['ok' => false, 'error' => '无法保存图片'];
        }
        @chmod($target, 0600);
        return ['ok' => true, 'path' => 'kyc/' . $name];
    }

    /** 读取证件图片（仅限鉴权后调用） */
    public static function kycRead(string $path): array
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        if ($path === '' || str_contains($path, '..') || !str_starts_with($path, 'kyc/')) {
            return ['ok' => false, 'error' => '路径无效'];
        }
        $file = DATA_PATH . '/uploads/' . $path;
        if (!is_file($file)) return ['ok' => false, 'error' => '文件不存在'];
        $info = @getimagesize($file);
        if (!$info) return ['ok' => false, 'error' => '文件损坏'];
        return ['ok' => true, 'file' => $file, 'mime' => (string)$info['mime']];
    }
}
