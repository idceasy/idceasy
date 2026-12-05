<?php
/**
 * 云市场实名核验（AppCode 鉴权）
 *
 * 适用于云市场中「身份证二要素、企业工商信息」类 API：请求头 Authorization: APPCODE xxxx。
 * 不同商品的参数名与返回结构略有差异，因此把参数名、成功值与取数路径做成配置项。
 */
return new class extends \plugins\Verification {
    public function info(): array
    {
        return [
            'id' => 'aliyun_market',
            'title' => '云市场实名核验',
            'version' => '1.0.0',
            'author' => 'idceasy',
            'description' => '对接云市场 AppCode 鉴权的实名核验接口（身份证二要素/企业信息）。参数名、成功值与返回路径可配置。',
            'fields' => [
                ['name' => 'endpoint', 'label' => '接口地址', 'type' => 'text', 'required' => true,
                 'help' => '云市场商品详情页给出的 HTTP 地址，需以 http(s):// 开头。'],
                ['name' => 'appcode', 'label' => 'AppCode', 'type' => 'password', 'required' => true],
                ['name' => 'method', 'label' => '请求方式', 'type' => 'select', 'options' => ['POST' => 'POST 表单', 'GET' => 'GET 查询']],
                ['name' => 'name_param', 'label' => '姓名参数名', 'type' => 'text', 'default' => 'name'],
                ['name' => 'id_param', 'label' => '证件号参数名', 'type' => 'text', 'default' => 'idcard'],
                ['name' => 'extra_params', 'label' => '附加参数', 'type' => 'textarea',
                 'help' => '每行 key=value，例如 type=idcard 或 license=1。'],
                ['name' => 'success_path', 'label' => '结果取值路径', 'type' => 'text', 'default' => 'data.Result',
                 'help' => '点分路径，如 data.Result；留空则直接使用响应根节点。'],
                ['name' => 'success_value', 'label' => '通过时的值', 'type' => 'text', 'default' => '01'],
                ['name' => 'reject_value', 'label' => '不匹配时的值', 'type' => 'text', 'default' => '02'],
                ['name' => 'message_path', 'label' => '提示语路径', 'type' => 'text', 'default' => 'data.Desc'],
                ['name' => 'ref_path', 'label' => '流水号路径', 'type' => 'text', 'default' => 'data.RequestId'],
                ['name' => 'fail_closed', 'label' => '接口异常时直接驳回', 'type' => 'checkbox',
                 'help' => '默认关闭：接口异常时转为人工审核，避免因上游故障拒绝真实客户。'],
                ['name' => 'test_name', 'label' => '测试姓名', 'type' => 'text'],
                ['name' => 'test_id', 'label' => '测试证件号', 'type' => 'text'],
            ],
        ];
    }

    public function submit(array $data, array $files = []): array
    {
        $endpoint = trim((string)$this->config('endpoint', ''));
        $appcode = trim((string)$this->config('appcode', ''));
        if ($endpoint === '' || $appcode === '') return $this->fail('请先在插件配置中填写接口地址与 AppCode');
        if (!preg_match('#^https?://#i', $endpoint)) return $this->fail('接口地址必须以 http:// 或 https:// 开头');

        $type = (string)($data['type'] ?? 'personal');
        $params = [
            (string)$this->config('name_param', 'name') => (string)($data['real_name'] ?? ''),
            (string)$this->config('id_param', 'idcard') => (string)($data['id_number'] ?? ''),
            'type' => $type === 'company' ? 'company' : 'idcard',
        ];
        foreach (preg_split('/\r?\n/', (string)$this->config('extra_params', '')) as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, '=')) continue;
            [$k, $v] = explode('=', $line, 2);
            if (trim($k) !== '') $params[trim($k)] = trim($v);
        }

        $res = $this->http(
            strtoupper((string)$this->config('method', 'POST')) === 'GET' ? 'GET' : 'POST',
            $endpoint,
            $params,
            ['Authorization: APPCODE ' . $appcode, 'Accept: application/json'],
            ['timeout' => 20]
        );
        if ($res['error'] !== '') return $this->fail('网络错误：' . $res['error']);
        if ($res['code'] >= 400) return $this->fail('上游返回 HTTP ' . $res['code']);
        $json = is_array($res['json']) ? $res['json'] : null;
        if ($json === null) return $this->fail('上游返回内容不是合法 JSON');

        $path = trim((string)$this->config('success_path', 'data.Result'));
        $value = $path === '' ? $json : $this->pick($json, $path);
        $value = is_scalar($value) ? (string)$value : '';
        $message = (string)$this->pick($json, (string)$this->config('message_path', 'data.Desc'), '');
        $ref = (string)$this->pick($json, (string)$this->config('ref_path', 'data.RequestId'), '');

        $successValue = (string)$this->config('success_value', '01');
        $rejectValue = (string)$this->config('reject_value', '02');
        if ($successValue !== '' && $value === $successValue) {
            return $this->decision('approved', $message !== '' ? $message : '实名核验通过', $ref, $json);
        }
        if ($rejectValue !== '' && $value === $rejectValue) {
            return $this->decision('rejected', $message !== '' ? $message : '姓名与证件号不一致', $ref, $json);
        }
        if ((string)$this->config('fail_closed', '0') === '1') {
            return $this->decision('rejected', $message !== '' ? $message : '上游未能确认实名信息', $ref, $json);
        }
        return $this->decision('pending', $message !== '' ? $message : '上游未给出明确结论，转人工审核', $ref, $json);
    }

    public function test(): array
    {
        $name = trim((string)$this->config('test_name', ''));
        $id = trim((string)$this->config('test_id', ''));
        if ($name === '' || $id === '') {
            return trim((string)$this->config('endpoint', '')) !== '' && trim((string)$this->config('appcode', '')) !== ''
                ? ['ok' => true, 'msg' => '配置已填写；填入测试姓名与证件号后可执行真实核验']
                : ['ok' => false, 'error' => '请填写接口地址与 AppCode'];
        }
        $res = $this->submit(['type' => 'personal', 'real_name' => $name, 'id_number' => $id]);
        return !empty($res['ok'])
            ? ['ok' => true, 'msg' => '接口连通，结论：' . ($res['status'] ?? '') . ' ' . ($res['message'] ?? '')]
            : ['ok' => false, 'error' => $res['error'] ?? '测试失败'];
    }
};
