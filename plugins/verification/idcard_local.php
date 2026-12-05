<?php
/**
 * 本地身份证规则校验
 *
 * 只校验 18 位居民身份证号码的校验位、出生日期与年龄，不校验姓名与证件号是否一致，
 * 因此结论为「待审核」，用于在人工审核前过滤明显错误的号码。
 * 需要真正的姓名核验时请使用云市场渠道或自建 KYC 接口。
 */
return new class extends \plugins\Verification {
    public function info(): array
    {
        return [
            'id' => 'idcard_local',
            'title' => '本地身份证校验',
            'version' => '1.0.0',
            'author' => 'idceasy',
            'description' => '校验 18 位身份证号校验位、出生日期与最低年龄，过滤错误号码后转入人工审核。不做姓名一致性核验。',
            'fields' => [
                ['name' => 'min_age', 'label' => '最低年龄', 'type' => 'number', 'default' => '16',
                 'help' => '低于该年龄直接驳回，填 0 表示不限制。'],
                ['name' => 'max_age', 'label' => '最高年龄', 'type' => 'number', 'default' => '100'],
            ],
        ];
    }

    public function submit(array $data, array $files = []): array
    {
        $id = strtoupper(preg_replace('/\s+/', '', (string)($data['id_number'] ?? '')));
        $name = trim((string)($data['real_name'] ?? ''));
        if (!preg_match('/^[1-9]\d{5}(18|19|20)\d{2}(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])\d{3}[\dX]$/', $id)) {
            return $this->decision('rejected', '身份证号码格式不正确');
        }
        if (!self::checksum($id)) {
            return $this->decision('rejected', '身份证号码校验位不通过，请核对后重新提交');
        }
        $birth = substr($id, 6, 8);
        $ts = strtotime($birth);
        if (!$ts || date('Ymd', $ts) !== $birth) {
            return $this->decision('rejected', '身份证中的出生日期无效');
        }
        $age = (int)floor((time() - $ts) / 31557600);
        $min = (int)$this->config('min_age', 16);
        $max = (int)$this->config('max_age', 100);
        if ($min > 0 && $age < $min) return $this->decision('rejected', '未达到最低年龄要求（' . $min . ' 周岁）');
        if ($max > 0 && $age > $max) return $this->decision('rejected', '年龄超出可受理范围');
        if (mb_strlen($name) < 2) return $this->decision('rejected', '请填写完整真实姓名');

        return $this->decision('pending', '身份证号规则校验通过，等待人工核验姓名与证件照片', '', [
            'birth' => $birth, 'age' => $age, 'gender' => ((int)$id[16] % 2 === 1 ? 'male' : 'female'),
        ]);
    }

    protected static function checksum(string $id): bool
    {
        $weights = [7, 9, 10, 5, 8, 4, 2, 1, 6, 3, 7, 9, 10, 5, 8, 4, 2];
        $codes = '10X98765432';
        $sum = 0;
        for ($i = 0; $i < 17; $i++) $sum += (int)$id[$i] * $weights[$i];
        return $codes[$sum % 11] === $id[17];
    }

    public function test(): array
    {
        return self::checksum('11010519491231002X')
            ? ['ok' => true, 'msg' => '校验算法运行正常']
            : ['ok' => false, 'error' => '校验算法异常'];
    }
};
