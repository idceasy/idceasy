<?php
/**
 * 通用 HTTP 兼容层货源驱动
 *
 * 适用于「JSON 接口 + 固定字段」的第三方系统。字段名可通过货源配置覆盖。
 * 复杂系统请参照 plugins/whmcs/Driver.php 或 plugins/cube/Driver.php 实现专用驱动。
 */
namespace plugins\generic;

class Driver extends \app\service\supplier\Driver
{
    protected function cfg(string $key, $default = null)
    {
        return $this->configValue($key, $default);
    }

    protected function request(string $path, array $data = []): array
    {
        $base = rtrim((string)($this->supplier['api_url'] ?? ''), '/');
        $url = $base . '/' . ltrim($path, '/');
        $method = strtoupper((string)$this->cfg('method', 'POST'));
        $key = (string)($this->supplier['api_key'] ?? $this->cfg('key', ''));
        $ch = curl_init($url);
        $headers = ['Accept: application/json'];
        if ($key !== '') $headers[] = 'X-API-KEY: ' . $key;
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => (int)$this->cfg('timeout', 30),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => (string)$this->cfg('verify_ssl', '1') !== '0',
            CURLOPT_SSL_VERIFYHOST => (string)$this->cfg('verify_ssl', '1') !== '0' ? 2 : 0,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'idceasy/' . \think\App::version(),
        ];
        if ($method === 'GET') {
            if ($data) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($data);
        } else {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_HTTPHEADER] = $headers;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false) throw new \RuntimeException('网络错误：' . $error);
        $json = json_decode((string)$body, true);
        if (!is_array($json)) throw new \RuntimeException('返回非 JSON：' . mb_substr((string)$body, 0, 160));
        return $json;
    }

    protected function rows(array $json, string $path): array
    {
        if ($path === '') return $json;
        $cur = $json;
        foreach (explode('.', $path) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) return [];
            $cur = $cur[$seg];
        }
        if (isset($cur[0]) || $cur === []) return $cur;
        return is_array($cur) ? [$cur] : [];
    }

    public function test(): array
    {
        try {
            $path = (string)$this->cfg('ping_path', 'ping');
            $this->request($path, ['action' => 'ping']);
            return $this->ok(['msg' => '通用兼容层连接成功']);
        } catch (\Throwable $e) {
            return $this->fail('通用兼容层: ' . $e->getMessage());
        }
    }

    public function fetchProducts(): array
    {
        $path = (string)$this->cfg('products_path', 'products');
        $rows = $this->rows($this->request($path), '');
        $idF = (string)$this->cfg('id_field', 'id');
        $nameF = (string)$this->cfg('name_field', 'name');
        $priceF = (string)$this->cfg('price_field', 'price');
        $cycleF = (string)$this->cfg('cycle_field', 'cycle');
        $curF = (string)$this->cfg('currency_field', 'currency');
        $currency = strtoupper((string)$this->cfg('currency', 'CNY'));
        $products = [];
        foreach ($rows as $p) {
            if (!is_array($p)) continue;
            $remoteId = (string)($p[$idF] ?? '');
            if ($remoteId === '') continue;
            $cycle = strtolower((string)($p[$cycleF] ?? 'monthly'));
            if (!in_array($cycle, ['monthly', 'quarterly', 'semiannual', 'annual', 'biennial', 'triennial', 'onetime'], true)) $cycle = 'monthly';
            $price = (float)($p[$priceF] ?? 0);
            $products[] = [
                'remote_id' => $remoteId,
                'name' => (string)($p[$nameF] ?? ('产品 ' . $remoteId)),
                'group' => (string)($p['group'] ?? $p['group_name'] ?? '默认'),
                'type' => in_array((string)($p['type'] ?? 'host'), ['host', 'vps', 'dedicated', 'ssl', 'domain', 'other'], true) ? (string)$p['type'] : 'host',
                'description' => strip_tags((string)($p['description'] ?? '')),
                'pricing' => [$cycle => ['price' => $price, 'setup_fee' => 0, 'currency' => (string)($p[$curF] ?? $currency)]],
                'stock' => 0,
                'raw' => $p,
            ];
        }
        return $this->ok(['products' => $products, 'msg' => '已拉取 ' . count($products) . ' 个产品']);
    }

    public function createService(array $mapping, array $params): array
    {
        try {
            $path = (string)$this->cfg('order_path', 'orders');
            $data = [
                'remote_id' => (string)$mapping['remote_id'],
                'domain' => (string)($params['domain'] ?? ''),
                'username' => (string)($params['username'] ?? ''),
                'password' => (string)($params['password'] ?? ''),
                'cycle' => (string)($params['cycle'] ?? 'monthly'),
            ];
            $res = $this->request($path, $data);
            $remoteId = (string)($res['id'] ?? $res['order_id'] ?? $res['data']['id'] ?? '');
            if ($remoteId === '' && !empty($res['error'])) return $this->fail('上游: ' . $res['error']);
            return $this->ok(['remote_id' => $remoteId ?: 'pending', 'msg' => '已提交到上游']);
        } catch (\Throwable $e) {
            return $this->fail('通用兼容层: ' . $e->getMessage());
        }
    }

    public function serviceAction(array $service, string $action, array $extra = []): array
    {
        $map = ['suspend' => 'suspend', 'unsuspend' => 'unsuspend', 'terminate' => 'terminate', 'password' => 'password'];
        $path = (string)$this->cfg('action_path', 'services');
        if (!isset($map[$action])) return $this->fail('该上游不支持操作：' . $action);
        try {
            $this->request($path, ['remote_id' => (string)$service['remote_id'], 'action' => $map[$action]] + $extra);
            return $this->ok(['msg' => '操作已提交']);
        } catch (\Throwable $e) {
            return $this->fail('通用兼容层: ' . $e->getMessage());
        }
    }

    public function fetchServices(array $services): array
    {
        $out = [];
        foreach ($services as $s) {
            $id = (string)$s['remote_id'];
            if ($id === '' || $id === 'pending') continue;
            $out[$id] = ['status' => 'active', 'nextduedate' => $s['expires_at'] ?? ''];
        }
        return $out;
    }

    public function renewService(array $service, int $months): array
    {
        return $this->serviceAction($service, 'renew', ['months' => $months])['ok']
            ? $this->ok(['msg' => '续费已提交']) : $this->fail('该上游不支持续费');
    }
}
