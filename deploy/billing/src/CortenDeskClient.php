<?php

declare(strict_types=1);

namespace Billing;

use RuntimeException;

/**
 * 只封装自动发货需要的三个 Admin API 调用：建号、改有效期、禁用用户。
 * 响应格式：{"code":0,"data":{...},"message":""}
 */
final class CortenDeskClient
{
    private string $baseUrl;

    private string $token;

    private int $timeout;

    public function __construct(array $config)
    {
        $this->baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');
        $this->token = (string) ($config['token'] ?? '');
        $this->timeout = max(1, (int) ($config['timeout'] ?? 15));

        if ($this->baseUrl === '' || $this->token === '') {
            throw new RuntimeException('Admin API 未配置 base_url 或 token');
        }
    }

    /** POST /api/v1/users —— 建号并一起设置配额与有效期。 */
    public function createUser(array $payload): array
    {
        return $this->request('POST', '/users', $payload);
    }

    /** POST /api/v1/users/{id}/entitlement —— 续费延长有效期。 */
    public function updateEntitlement(int $userId, array $payload): array
    {
        return $this->request('POST', '/users/'.$userId.'/entitlement', $payload);
    }

    /** POST /api/v1/users/{id}/disable —— 退款后停用账号并撤销登录态。 */
    public function disableUser(int $userId): array
    {
        return $this->request('POST', '/users/'.$userId.'/disable', []);
    }

    private function request(string $method, string $path, array $body): array
    {
        $url = $this->baseUrl.$path;
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$this->token,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeout,
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        // PHP 8 起 curl_close() 已无实际作用，8.5 调用会触发 deprecated 警告并污染 JSON 输出。

        if ($raw === false) {
            throw new RuntimeException("调用 CortenDesk API 失败: {$error}");
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw new RuntimeException("CortenDesk API 返回非 JSON (HTTP {$status}): ".mb_substr($raw, 0, 300));
        }

        if (($decoded['code'] ?? -1) !== 0 || $status >= 400) {
            $msg = (string) ($decoded['message'] ?? 'unknown error');
            throw new RuntimeException("CortenDesk API 拒绝 (HTTP {$status}): {$msg}");
        }

        return (array) ($decoded['data'] ?? []);
    }
}
