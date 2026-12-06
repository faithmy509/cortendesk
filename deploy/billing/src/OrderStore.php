<?php

declare(strict_types=1);

namespace Billing;

use PDO;
use RuntimeException;

/**
 * 订单号 → 账号 的本地映射。用 SQLite 单文件，跟着容器卷持久化。
 * 幂等的唯一依据就是 orders.order_no 的 UNIQUE 约束。
 */
final class OrderStore
{
    private PDO $pdo;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (! is_dir($dir) && ! mkdir($dir, 0777, true) && ! is_dir($dir)) {
            throw new RuntimeException("无法创建数据目录: {$dir}");
        }

        $this->pdo = new PDO('sqlite:'.$dbPath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');

        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS orders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_no TEXT NOT NULL UNIQUE,
    sku TEXT NOT NULL,
    plan_label TEXT NOT NULL,
    months INTEGER NOT NULL,
    username TEXT NOT NULL,
    password_plain TEXT NOT NULL,
    user_id INTEGER,
    device_limit INTEGER NOT NULL,
    valid_from TEXT NOT NULL,
    valid_until TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'active',
    callback_count INTEGER NOT NULL DEFAULT 1,
    buyer TEXT,
    note TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
SQL);
        $this->pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_no TEXT NOT NULL,
    action TEXT NOT NULL,
    detail TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL
);
SQL);
    }

    /** 已存在则返回原记录（幂等），否则 null。 */
    public function find(string $orderNo): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE order_no = ?');
        $stmt->execute([$orderNo]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** 同一订单再次回调，只累加计数，不重建账号。 */
    public function noteCallback(string $orderNo): void
    {
        $stmt = $this->pdo->prepare('UPDATE orders SET callback_count = callback_count + 1, updated_at = ? WHERE order_no = ?');
        $stmt->execute([$this->now(), $orderNo]);
        $this->event($orderNo, 'duplicate_callback', '幂等命中，未重建账号');
    }

    public function insert(array $row): void
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
INSERT INTO orders
  (order_no, sku, plan_label, months, username, password_plain, user_id,
   device_limit, valid_from, valid_until, status, buyer, note, created_at, updated_at)
VALUES
  (:order_no, :sku, :plan_label, :months, :username, :password_plain, :user_id,
   :device_limit, :valid_from, :valid_until, 'active', :buyer, :note, :created_at, :updated_at)
SQL);
        $stmt->execute([
            ':order_no' => $row['order_no'],
            ':sku' => $row['sku'],
            ':plan_label' => $row['plan_label'],
            ':months' => $row['months'],
            ':username' => $row['username'],
            ':password_plain' => $row['password_plain'],
            ':user_id' => $row['user_id'],
            ':device_limit' => $row['device_limit'],
            ':valid_from' => $row['valid_from'],
            ':valid_until' => $row['valid_until'],
            ':buyer' => $row['buyer'],
            ':note' => $row['note'],
            ':created_at' => $this->now(),
            ':updated_at' => $this->now(),
        ]);
        $this->event($row['order_no'], 'created', "新建账号 {$row['username']}，规格 {$row['plan_label']}");
    }

    /** 续费：在原有到期时间上顺延，写回 orders 与审计事件。 */
    public function extend(string $orderNo, string $newValidUntil, int $addedMonths): void
    {
        $stmt = $this->pdo->prepare('UPDATE orders SET valid_until = ?, updated_at = ? WHERE order_no = ?');
        $stmt->execute([$newValidUntil, $this->now(), $orderNo]);
        $this->event($orderNo, 'renewed', "续费 {$addedMonths} 个月，新到期 {$newValidUntil}");
    }

    public function markDisabled(string $orderNo, string $reason): void
    {
        $stmt = $this->pdo->prepare("UPDATE orders SET status = 'disabled', updated_at = ? WHERE order_no = ?");
        $stmt->execute([$this->now(), $orderNo]);
        $this->event($orderNo, 'disabled', $reason);
    }

    public function event(string $orderNo, string $action, string $detail = ''): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO events (order_no, action, detail, created_at) VALUES (?, ?, ?, ?)');
        $stmt->execute([$orderNo, $action, $detail, $this->now()]);
    }

    public function recent(int $limit = 50): array
    {
        $limit = max(1, min($limit, 200));
        $stmt = $this->pdo->query("SELECT order_no, username, plan_label, valid_until, status, callback_count, created_at FROM orders ORDER BY id DESC LIMIT {$limit}");

        return $stmt->fetchAll();
    }

    public function events(string $orderNo, int $limit = 50): array
    {
        $limit = max(1, min($limit, 200));
        $stmt = $this->pdo->prepare("SELECT action, detail, created_at FROM events WHERE order_no = ? ORDER BY id DESC LIMIT {$limit}");
        $stmt->execute([$orderNo]);

        return $stmt->fetchAll();
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Shanghai')))->format('Y-m-d H:i:s');
    }
}
