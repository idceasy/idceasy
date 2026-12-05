<?php
/**
 * 实名认证插件基类
 *
 * 一个认证渠道负责把「姓名 + 证件号（+ 企业资料）」提交给上游核验，并返回核验结论。
 * 上游可以是人工审核队列、本地规则校验、云市场三要素接口或企业自建的 KYC 服务。
 *
 * submit() 返回：
 *   ['ok'=>true,  'status'=>'approved', 'ref'=>'上游流水号', 'message'=>'核验通过', 'result'=>[]]
 *   ['ok'=>true,  'status'=>'pending',  'ref'=>'', 'message'=>'已提交，等待人工审核']
 *   ['ok'=>true,  'status'=>'rejected', 'ref'=>'', 'message'=>'姓名与证件号不一致']
 *   ['ok'=>false, 'error'=>'网络错误：...']       // 保存为待审核，不直接拒绝用户
 *
 * $data 字段：type(personal/company)、real_name、id_type、id_number、company_name、
 *            license_no、contact_name、contact_phone、user_id
 * $files 字段：id_front、id_back、license_img（相对 data/uploads/ 的路径）
 */
namespace plugins;

require_once __DIR__ . '/PluginBase.php';
require_once __DIR__ . '/Http.php';

abstract class Verification extends PluginBase
{
    use Http;

    abstract public function submit(array $data, array $files = []): array;

    /** 主动查询核验结果（异步审核的上游使用） */
    public function query(string $ref): array
    {
        return ['ok' => true, 'status' => 'pending', 'message' => ''];
    }

    /** true 表示该渠道依赖人工审核，提交后不调用远程接口 */
    public function manual(): bool
    {
        return false;
    }

    /** 支持的认证主体 */
    public function supports(): array
    {
        return ['personal', 'company'];
    }

    public function test(): array
    {
        return ['ok' => true, 'msg' => '该认证渠道无需连通性测试'];
    }

    protected function decision(string $status, string $message = '', string $ref = '', array $result = []): array
    {
        return $this->ok([
            'status' => $status, 'message' => $message, 'ref' => $ref, 'result' => $result,
        ]);
    }

    /** 从点分路径读取数组值：data.Result */
    protected function pick(array $data, string $path, $default = null)
    {
        foreach (explode('.', $path) as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) return $default;
            $data = $data[$key];
        }
        return $data;
    }
}
