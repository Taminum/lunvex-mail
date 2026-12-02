<?php

declare(strict_types=1);

namespace LunvexMail\Admin;

use PDO;

/**
 * Bounded, strictly redacted structured event log for ingest, auth, backup, cleanup, spam, and admin operations.
 */
final class EventLogger
{
    public const CHANNEL_INGEST = 'ingest';
    public const CHANNEL_AUTH = 'auth';
    public const CHANNEL_BACKUP = 'backup';
    public const CHANNEL_CLEANUP = 'cleanup';
    public const CHANNEL_SPAM = 'spam';
    public const CHANNEL_ADMIN = 'admin';

    public const SEVERITY_INFO = 'info';
    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_ERROR = 'error';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed>|null $context
     */
    public function log(
        string $channel,
        string $severity,
        string $eventCode,
        string $message,
        ?array $context = null,
    ): void {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO system_events (channel, severity, event_code, message, context_json, created_at)
                 VALUES (:channel, :severity, :code, :msg, :ctx, UTC_TIMESTAMP())'
            );
            $stmt->execute([
                'channel' => mb_substr($channel, 0, 32),
                'severity' => in_array($severity, [self::SEVERITY_INFO, self::SEVERITY_WARNING, self::SEVERITY_ERROR], true)
                    ? $severity
                    : self::SEVERITY_INFO,
                'code' => mb_substr($eventCode, 0, 64),
                'msg' => mb_substr($message, 0, 512),
                'ctx' => $context !== null
                    ? json_encode(AuditLogService::redactArray($context), JSON_UNESCAPED_UNICODE)
                    : null,
            ]);
        } catch (\Throwable $e) {
            // Never break mail delivery or login flow if auxiliary event logging fails
            error_log('[lunvex-event-log-fallback] ' . $e->getMessage());
        }
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function listEvents(
        int $page = 1,
        int $perPage = 30,
        ?string $channel = null,
        ?string $severity = null,
        ?string $search = null,
    ): array {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $offset = ($page - 1) * $perPage;

        $where = ['1=1'];
        $params = [];

        if ($channel !== null && $channel !== '' && $channel !== 'all') {
            $where[] = 'channel = :channel';
            $params['channel'] = $channel;
        }
        if ($severity !== null && $severity !== '' && $severity !== 'all') {
            $where[] = 'severity = :severity';
            $params['severity'] = $severity;
        }
        $q = trim((string) ($search ?? ''));
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where[] = '(event_code LIKE :q1 ESCAPE \'\\\\\' OR message LIKE :q2 ESCAPE \'\\\\\')';
            $params['q1'] = $like;
            $params['q2'] = $like;
        }

        $whereSql = implode(' AND ', $where);
        $cnt = $this->pdo->prepare("SELECT COUNT(*) FROM system_events WHERE {$whereSql}");
        $cnt->execute($params);
        $total = (int) $cnt->fetchColumn();

        $sql = "SELECT id, channel, severity, event_code, message, context_json, created_at
                FROM system_events
                WHERE {$whereSql}
                ORDER BY id DESC
                LIMIT {$perPage} OFFSET {$offset}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $ctx = is_string($row['context_json']) ? json_decode($row['context_json'], true) : null;
            $items[] = [
                'id' => (int) $row['id'],
                'channel' => (string) $row['channel'],
                'severity' => (string) $row['severity'],
                'eventCode' => (string) $row['event_code'],
                'message' => (string) $row['message'],
                'context' => is_array($ctx) ? $ctx : null,
                'createdAtUtc' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
            ];
        }

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
        ];
    }

    public function pruneOlderThanDays(int $days = 90): int
    {
        $days = max(7, min(365, $days));
        $stmt = $this->pdo->prepare('DELETE FROM system_events WHERE created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL :days DAY)');
        $stmt->bindValue(':days', $days, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount();
    }
}
