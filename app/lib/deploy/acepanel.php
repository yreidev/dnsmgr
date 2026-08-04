<?php

namespace app\lib\deploy;

use app\lib\DeployInterface;
use Exception;

class acepanel implements DeployInterface
{
    private $logger;
    private $url;
    private $id;
    private $token;
    private $proxy;

    public function __construct($config)
    {
        $this->url = rtrim($config['url'], '/');
        $this->id = $config['id'];
        $this->token = $config['token'];
        $this->proxy = $config['proxy'] == 1;
    }

    public function check()
    {
        if (empty($this->url) || empty($this->id) || empty($this->token)) throw new Exception('请填写完整面板地址和访问令牌');

        $this->requestJson('/user/info', null, 'GET');
        return true;
    }

    public function deploy($fullchain, $privatekey, $config, &$info)
    {
        if ($config['type'] == '1') {
            $this->deployPanel($fullchain, $privatekey);
            $this->log("面板证书部署成功");
            return;
        }
        $sites = explode("\n", $config['sites']);
        $sites = array_values(array_filter(array_map('trim', $sites)));
        if (empty($sites)) throw new Exception('要部署的网站不存在');
        $success = 0;
        $errors = [];
        $syncCertificate = !array_key_exists('sync_cert', $config) || intval($config['sync_cert']) === 1;
        if ($syncCertificate) {
            $this->syncCertificate($fullchain, $privatekey, $config, $info);
        }
        foreach ($sites as $site) {
            try {
                $this->deploySite($site, $fullchain, $privatekey);
                $this->log("网站 {$site} 证书部署成功");
                $success++;
            } catch (Exception $e) {
                $errors[] = "{$site}: " . $e->getMessage();
                $this->log("网站 {$site} 证书部署失败：" . $e->getMessage());
            }
        }
        if ($success === 0) throw new Exception(implode('；', $errors));
    }

    private function deployPanel($fullchain, $privatekey)
    {
        $data = [
            'cert' => $fullchain,
            'key' => $privatekey,
        ];
        $this->requestJson('/setting/cert', $data);
        return true;
    }

    private function deploySite($name, $fullchain, $privatekey)
    {
        $data = [
            'name' => $name,
            'cert' => $fullchain,
            'key' => $privatekey,
        ];
        $this->requestJson('/website/cert', $data);
        return true;
    }

    public function setLogger($func)
    {
        $this->logger = $func;
    }

    private function log($txt)
    {
        if ($this->logger) {
            call_user_func($this->logger, $txt);
        }
    }

    private function syncCertificate($fullchain, $privatekey, $config, &$info)
    {
        $certificateId = intval($config['certificate_id'] ?? 0);
        if ($certificateId <= 0) {
            $certificateId = intval($info['panel_certificate_id'] ?? 0);
        }
        if ($certificateId <= 0 && !empty($info['panel_certificates']) && is_array($info['panel_certificates'])) {
            foreach ($info['panel_certificates'] as $item) {
                $certificateId = intval($item['certificate_id'] ?? 0);
                if ($certificateId > 0) break;
            }
        }
        $domains = !empty($config['domainList']) && is_array($config['domainList'])
            ? array_values(array_filter(array_map('trim', $config['domainList'])))
            : [];

        if ($certificateId > 0) {
            try {
                $existing = $this->requestJson('/cert/cert/' . $certificateId, null, 'GET');
                $existing = is_array($existing['data'] ?? null) ? $existing['data'] : $existing;
            } catch (Exception $e) {
                $message = $e->getMessage();
                $missing = strpos($message, 'HTTP 404') !== false || stripos($message, 'record not found') !== false;
                if (!empty($config['certificate_id']) || !$missing) throw $e;
                $this->log("面板证书ID={$certificateId}已失效，将重新创建证书记录");
                $certificateId = 0;
            }
        }
        $created = false;
        if ($certificateId <= 0) {
            $result = $this->requestJson('/cert/cert/upload', ['cert' => $fullchain, 'key' => $privatekey]);
            $certificateId = $this->extractId($result);
            if ($certificateId <= 0) throw new Exception('面板证书上传成功但未返回证书ID');
            $created = true;
        }

        if (!$created) {
            // Keep the panel record global; website files are updated separately below.
            $existing['website_id'] = 0;
            $payload = $this->buildCertificatePayload($certificateId, $existing, $fullchain, $privatekey, $domains);
            $this->requestJson('/cert/cert/' . $certificateId, $payload, 'PUT');
        }

        $info['panel_certificate_id'] = $certificateId;
        $info['panel_certificates'] = [
            '_shared' => ['certificate_id' => $certificateId, 'website_id' => 0],
        ];
        $this->log("已同步面板证书记录，证书ID={$certificateId}");
    }

    private function buildCertificatePayload($id, $existing, $fullchain, $privatekey, $domains)
    {
        $domains = $domains ?: (is_array($existing['domains'] ?? null) ? $existing['domains'] : []);
        if (empty($domains)) throw new Exception('无法确定面板证书域名');
        $alias = new \stdClass();
        if (is_array($existing['alias'] ?? null)) {
            foreach ($existing['alias'] as $key => $value) {
                if (!is_int($key)) $alias->{(string)$key} = (string)$value;
            }
        }
        return [
            'id' => $id,
            'type' => 'upload',
            'domains' => $domains,
            'alias' => $alias,
            'cert' => $fullchain,
            'key' => $privatekey,
            'script' => (string)($existing['script'] ?? ''),
            'auto_renewal' => false,
            'account_id' => intval($existing['account_id'] ?? 0),
            'dns_id' => intval($existing['dns_id'] ?? 0),
            'website_id' => intval($existing['website_id'] ?? 0),
        ];
    }

    private function extractId($result)
    {
        if (!is_array($result)) return 0;
        if (isset($result['data']) && is_array($result['data'])) {
            $id = $this->extractId($result['data']);
            if ($id > 0) return $id;
        }
        if (isset($result['id']) && is_numeric($result['id'])) return intval($result['id']);
        if (isset($result['certificate_id']) && is_numeric($result['certificate_id'])) return intval($result['certificate_id']);
        return 0;
    }

    private function request($path, $params, $method = 'POST')
    {
        $url = $this->url . '/api' . $path;
        $body = $method == 'GET' ? null : json_encode($params);
        $sign = $this->signRequest($method, $url, $body, $this->id, $this->token);
        $response = http_request($url, $body, null, null, [
            'Content-Type' => 'application/json',
            'X-Timestamp' => $sign['timestamp'],
            'Authorization' => 'HMAC-SHA256 Credential=' . $sign['id'] . ', Signature=' . $sign['signature']
        ], $this->proxy, $method);
        if (($response['code'] ?? 0) < 200 || ($response['code'] ?? 0) >= 300) {
            throw new Exception('面板接口请求失败 HTTP ' . ($response['code'] ?? 0) . ': ' . ($response['body'] ?? ''));
        }
        return $response['body'];
    }

    private function requestJson($path, $params = null, $method = 'POST')
    {
        $response = $this->request($path, $params, $method);
        $result = json_decode($response, true);
        if (!is_array($result)) throw new Exception($response ?: '返回数据解析失败');
        if (($result['msg'] ?? '') !== 'success') throw new Exception($result['msg'] ?? '面板接口返回失败');
        return $result;
    }

    private function signRequest($method, $url, $body, $id, $token)
    {
        // 解析URL并获取路径
        $parsedUrl = parse_url($url);
        $path = $parsedUrl['path'];
        $query = $this->canonicalQuery($parsedUrl['query'] ?? '');

        // 规范化路径
        $canonicalPath = $path;
        if (!str_starts_with($path, '/api')) {
            $apiPos = strpos($path, '/api');
            if ($apiPos !== false) {
                $canonicalPath = substr($path, $apiPos);
            }
        }

        // 构造规范化请求
        $canonicalRequest = implode("\n", [
            $method,
            $canonicalPath,
            $query,
            hash('sha256', $body ?: '')
        ]);

        // 计算签名
        $timestamp = (string)time();
        $stringToSign = implode("\n", [
            'HMAC-SHA256',
            $timestamp,
            hash('sha256', $canonicalRequest)
        ]);
        $signature = hash_hmac('sha256', $stringToSign, $token);

        return [
            'timestamp' => $timestamp,
            'signature' => $signature,
            'id' => $id
        ];
    }

    private function canonicalQuery($query)
    {
        if ($query === '') return '';
        $params = [];
        foreach (explode('&', $query) as $part) {
            if ($part === '') continue;
            $pair = explode('=', $part, 2);
            $key = urldecode($pair[0]);
            $value = urldecode($pair[1] ?? '');
            $params[$key][] = $value;
        }
        ksort($params, SORT_STRING);
        $encoded = [];
        foreach ($params as $key => $values) {
            foreach ($values as $value) {
                $encoded[] = $this->queryEscape($key) . '=' . $this->queryEscape($value);
            }
        }
        return implode('&', $encoded);
    }

    private function queryEscape($value)
    {
        return str_replace('%7E', '~', urlencode($value));
    }
}
