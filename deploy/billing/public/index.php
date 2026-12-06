<?php

declare(strict_types=1);

/**
 * 自动发货中间层入口。路由：
 *   POST /fulfill   付款回调：建号并返回账号密码（幂等）
 *   POST /renew     续费：延长有效期
 *   POST /refund    退款：停用账号
 *   GET  /health    健康检查（无需鉴权）
 *
 * 除 /health 外，所有请求需带请求头 X-Api-Key: <config.api_key>
 */
require dirname(__DIR__).'/src/OrderStore.php';
require dirname(__DIR__).'/src/CortenDeskClient.php';
require dirname(__DIR__).'/src/FulfillmentService.php';

use Billing\CortenDeskClient;
use Billing\FulfillmentService;
use Billing\OrderStore;

header('Content-Type: application/json; charset=utf-8');

$configPath = dirname(__DIR__).'/config.php';
if (! is_file($configPath)) {
    http_response_code(500);
    echo json_encode(['code' => 500, 'message' => 'config.php 不存在，请从 config.example.php 复制并填写'], JSON_UNESCAPED_UNICODE);
    exit;
}

$config = require $configPath;
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

function respond(int $http, int $code, mixed $data, string $message = ''): void
{
    http_response_code($http);
    echo json_encode(['code' => $code, 'data' => $data, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function readBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);

    return is_array($data) ? $data : [];
}

if ($path === '/health' && $method === 'GET') {
    respond(200, 0, ['status' => 'ok', 'time' => date('Y-m-d H:i:s')], 'ok');
}

$key = $_SERVER['HTTP_X_API_KEY'] ?? '';
if (! is_string($key) || $key === '' || ! hash_equals((string) ($config['api_key'] ?? ''), $key)) {
    respond(401, 1001, null, 'X-Api-Key 无效');
}

try {
    $store = new OrderStore(dirname(__DIR__).'/data/billing.sqlite');
    $client = new CortenDeskClient($config['admin_api'] ?? []);
    $service = new FulfillmentService($config, $store, $client);

    if ($path === '/fulfill' && $method === 'POST') {
        $body = readBody();
        respond(200, 0, $service->fulfill($body), 'ok');
    }

    if ($path === '/renew' && $method === 'POST') {
        $body = readBody();
        $orderNo = trim((string) ($body['order_no'] ?? ''));
        if ($orderNo === '') {
            respond(400, 1002, null, '缺少 order_no');
        }
        $months = isset($body['months']) ? (int) $body['months'] : null;
        respond(200, 0, $service->renew($orderNo, (string) ($body['sku'] ?? ''), $months), 'ok');
    }

    if ($path === '/refund' && $method === 'POST') {
        $body = readBody();
        $orderNo = trim((string) ($body['order_no'] ?? ''));
        if ($orderNo === '') {
            respond(400, 1002, null, '缺少 order_no');
        }
        respond(200, 0, $service->refund($orderNo, (string) ($body['reason'] ?? '退款')), 'ok');
    }

    if ($path === '/orders' && $method === 'GET') {
        respond(200, 0, ['orders' => $store->recent(100)], 'ok');
    }

    if ($path === '/events' && $method === 'GET') {
        $orderNo = trim((string) ($_GET['order_no'] ?? ''));
        if ($orderNo === '') {
            respond(400, 1002, null, '缺少 order_no');
        }
        respond(200, 0, ['events' => $store->events($orderNo)], 'ok');
    }

    respond(404, 1004, null, '未知接口: '.$method.' '.$path);
} catch (Throwable $e) {
    respond(500, 1005, null, $e->getMessage());
}
