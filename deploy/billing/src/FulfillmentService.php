<?php

declare(strict_types=1);

namespace Billing;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** 发货业务：规格映射 → 幂等建号 → 生成文案；另外处理续费与退款。 */
final class FulfillmentService
{
    private array $config;

    private OrderStore $store;

    private CortenDeskClient $client;

    private DateTimeZone $tz;

    public function __construct(array $config, OrderStore $store, CortenDeskClient $client)
    {
        $this->config = $config;
        $this->store = $store;
        $this->client = $client;
        $this->tz = new DateTimeZone((string) ($config['defaults']['timezone'] ?? 'Asia/Shanghai'));
    }

    /**
     * 付款回调。同一个 order_no 永远返回第一次生成的账号密码。
     *
     * @param  array{order_no:string,sku:string,buyer?:string,note?:string}  $input
     */
    public function fulfill(array $input): array
    {
        $orderNo = trim((string) ($input['order_no'] ?? ''));
        $sku = trim((string) ($input['sku'] ?? ''));
        if ($orderNo === '' || $sku === '') {
            throw new RuntimeException('缺少 order_no 或 sku');
        }

        // 幂等：先查本地映射
        $existing = $this->store->find($orderNo);
        if ($existing !== null) {
            $this->store->noteCallback($orderNo);

            return $this->deliveryPayload($existing, $existing['callback_count'] + 1 > 2);
        }

        $plan = $this->resolvePlan($sku);
        $now = new DateTimeImmutable('now', $this->tz);
        $validFrom = $now;
        $validUntil = $now->modify('+'.$plan['months'].' months');
        $fmt = 'Y-m-d\TH:i'; // 不带时区 → CortenDesk 按北京时间解释

        $username = $this->randomUsername();
        $password = $this->randomPassword();
        $deviceLimit = (int) ($this->config['defaults']['device_limit'] ?? 150);

        $created = $this->client->createUser([
            'username' => $username,
            'password' => $password,
            'name' => mb_substr('发货 '.mb_substr($orderNo, 0, 30), 0, 255),
            'note' => mb_substr('自动发货 规格='.$plan['label'].' 买家='.($input['buyer'] ?? '').' 订单='.$orderNo, 0, 1000),
            'device_limit' => $deviceLimit,
            'valid_from' => $validFrom->format($fmt),
            'valid_until' => $validUntil->format($fmt),
        ]);

        $this->store->insert([
            'order_no' => $orderNo,
            'sku' => $sku,
            'plan_label' => $plan['label'],
            'months' => $plan['months'],
            'username' => $username,
            'password_plain' => $password,
            'user_id' => (int) ($created['id'] ?? 0),
            'device_limit' => $deviceLimit,
            'valid_from' => $validFrom->format('Y-m-d H:i:s'),
            'valid_until' => $validUntil->format('Y-m-d H:i:s'),
            'buyer' => (string) ($input['buyer'] ?? ''),
            'note' => (string) ($input['note'] ?? ''),
        ]);

        return $this->deliveryPayload($this->store->find($orderNo), false);
    }

    /** 续费：把有效期从当前到期点（若已过期则从现在）顺延 N 个月。 */
    public function renew(string $orderNo, ?string $sku = null, ?int $months = null): array
    {
        $order = $this->store->find($orderNo);
        if ($order === null) {
            throw new RuntimeException('订单不存在: '.$orderNo);
        }
        if ($order['status'] !== 'active') {
            throw new RuntimeException('订单当前状态不是 active，无法续费: '.$order['status']);
        }

        if ($months === null) {
            $months = $sku !== null && $sku !== ''
                ? $this->resolvePlan($sku)['months']
                : (int) $order['months'];
        }
        if ($months <= 0) {
            throw new RuntimeException('续费月数必须大于 0');
        }

        $now = new DateTimeImmutable('now', $this->tz);
        $current = new DateTimeImmutable((string) $order['valid_until'], $this->tz);
        $base = $current > $now ? $current : $now;
        $newUntil = $base->modify('+'.$months.' months');

        $this->client->updateEntitlement((int) $order['user_id'], [
            'device_limit' => (int) $order['device_limit'],
            'valid_from' => (new DateTimeImmutable((string) $order['valid_from'], $this->tz))->format('Y-m-d\TH:i'),
            'valid_until' => $newUntil->format('Y-m-d\TH:i'),
        ]);

        $this->store->extend($orderNo, $newUntil->format('Y-m-d H:i:s'), $months);

        return $this->deliveryPayload($this->store->find($orderNo), false);
    }

    /** 退款：停用账号并撤销其客户端令牌/会话。 */
    public function refund(string $orderNo, string $reason = '退款'): array
    {
        $order = $this->store->find($orderNo);
        if ($order === null) {
            throw new RuntimeException('订单不存在: '.$orderNo);
        }

        if ($order['status'] === 'active') {
            $this->client->disableUser((int) $order['user_id']);
        }
        $this->store->markDisabled($orderNo, $reason);

        return ['order_no' => $orderNo, 'status' => 'disabled', 'username' => $order['username']];
    }

    /** 解析商品规格：先精确匹配配置的 key，再中文/别名模糊匹配。 */
    private function resolvePlan(string $sku): array
    {
        $key = strtolower(trim($sku));
        $plans = $this->config['plans'] ?? [];

        if (isset($plans[$key])) {
            return ['months' => (int) $plans[$key]['months'], 'label' => (string) $plans[$key]['label']];
        }

        foreach ($plans as $name => $plan) {
            if ($name !== '' && str_contains($key, strtolower((string) $name))) {
                return ['months' => (int) $plan['months'], 'label' => (string) $plan['label']];
            }
        }

        if (str_contains($key, '年') || str_contains($key, 'year') || str_contains($key, '12')) {
            return ['months' => 12, 'label' => '一年'];
        }
        if (str_contains($key, '月') || str_contains($key, 'month') || str_contains($key, '30')) {
            return ['months' => 1, 'label' => '单月'];
        }

        throw new RuntimeException('无法识别的规格 sku: '.$sku.'（可配置 plans 增加别名）');
    }

    private function deliveryPayload(array $order, bool $duplicate): array
    {
        return [
            'order_no' => $order['order_no'],
            'duplicate' => $duplicate,
            'username' => $order['username'],
            'password' => $order['password_plain'],
            'user_id' => (int) $order['user_id'],
            'plan' => $order['plan_label'],
            'device_limit' => (int) $order['device_limit'],
            'valid_from' => $order['valid_from'],
            'valid_until' => $order['valid_until'],
            'status' => $order['status'],
            'message' => $this->renderMessage($order),
        ];
    }

    private function renderMessage(array $order): string
    {
        $d = $this->config['delivery'] ?? [];
        $lines = [
            '{username}' => (string) $order['username'],
            '{password}' => (string) $order['password_plain'],
            '{console}' => (string) ($d['console_url'] ?? ''),
            '{id_server}' => (string) ($d['id_server'] ?? ''),
            '{relay_server}' => (string) ($d['relay_server'] ?? ''),
            '{key}' => (string) ($d['key'] ?? ''),
            '{client_download}' => (string) ($d['client_download'] ?? ''),
            '{valid_until}' => (string) $order['valid_until'],
            '{plan}' => (string) $order['plan_label'],
            '{order_no}' => (string) $order['order_no'],
        ];
        foreach (['id_server', 'relay_server', 'key', 'client_download'] as $k) {
            $lines['{'.$k.'_line}'] = $lines['{'.$k.'}'] !== '' ? ucfirst(str_replace('_', ' ', $k)).': '.$lines['{'.$k.'}'] : '';
        }

        $text = (string) ($this->config['message_template'] ?? '账号：{username} 密码：{password}');
        $text = strtr($text, $lines);

        // 去掉留空配置项产生的空行
        return preg_replace('/\n{2,}/', "\n", trim($text)) ?? $text;
    }

    private function randomUsername(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';

        return 'u'.substr($this->randomString($alphabet, 9), 0, 10);
    }

    private function randomPassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789!@#$%';

        return $this->randomString($alphabet, 16);
    }

    private function randomString(string $alphabet, int $length): string
    {
        $max = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }

        return $out;
    }
}
