<?php

declare(strict_types=1);

namespace LunvexMail\Admin;

use PDO;

/**
 * Persists redacted administrative audit events and provides paginated inspection.
 */
final class AuditLogService
{
    private const REDACTED_KEYS = [
        'password',
        'passwordhash',
        'currentpassword',
        'newpassword',
        'secret',
        'token',
        'csrftoken',
        'rclonepassword',
        'cryptpassword',
        'otp',
        'otpcode',
        'body',
        'textbody',
        'htmlbody',
        'raweml',
        'rawheaders',
        'credentials',
        'authorization',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function record(
        ?int $ownerId,
        string $action,
        string $targetType,
        ?string $targetId,
        ?array $before,
        ?array $after,
        ?string $clientIp = null,
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO admin_audit_logs (
                owner_id, action, target_type, target_id, before_json, after_json, client_ip, created_at
             ) VALUES (
                :owner_id, :action, :target_type, :target_id, :before_json, :after_json, :client_ip, UTC_TIMESTAMP()
             )'
        );
        $stmt->execute([
            'owner_id' => $ownerId,
            'action' => mb_substr($action, 0, 80),
            'target_type' => mb_substr($targetType, 0, 64),
            'target_id' => $targetId !== null ? mb_substr($targetId, 0, 128) : null,
            'before_json' => $before !== null ? json_encode(self::redactArray($before), JSON_UNESCAPED_UNICODE) : null,
            'after_json' => $after !== null ? json_encode(self::redactArray($after), JSON_UNESCAPED_UNICODE) : null,
            'client_ip' => $clientIp !== null ? mb_substr($clientIp, 0, 64) : null,
        ]);
    }

    /**
     * @param array<string|int, mixed> $data
     * @return array<string|int, mixed>
     */
    public static function redactArray(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $normalizedKey = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', (string) $key));
            if (in_array($normalizedKey, self::REDACTED_KEYS, true)) {
                $out[$key] = '[REDACTED]';
                continue;
            }
            if (is_array($value)) {
                $out[$key] = self::redactArray($value);
            } elseif (is_string($value) && strlen($value) > 512) {
                $out[$key] = mb_substr($value, 0, 512) . '…';
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function listLogs(int $page = 1, int $perPage = 25, ?string $search = null): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $offset = ($page - 1) * $perPage;

        $where = '1=1';
        $params = [];
        $q = trim((string) ($search ?? ''));
        if ($q !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where = '(l.action LIKE :q1 ESCAPE \'\\\\\' OR l.target_type LIKE :q2 ESCAPE \'\\\\\' OR COALESCE(l.target_id, \'\') LIKE :q3 ESCAPE \'\\\\\')';
            $params = ['q1' => $like, 'q2' => $like, 'q3' => $like];
        }

        $cnt = $this->pdo->prepare("SELECT COUNT(*) FROM admin_audit_logs l WHERE {$where}");
        $cnt->execute($params);
        $total = (int) $cnt->fetchColumn();

        $sql = "SELECT l.id, l.owner_id, o.username, l.action, l.target_type, l.target_id,
                       l.before_json, l.after_json, l.client_ip, l.created_at
                FROM admin_audit_logs l
                LEFT JOIN owners o ON o.id = l.owner_id
                WHERE {$where}
                ORDER BY l.id DESC
                LIMIT {$perPage} OFFSET {$offset}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $before = is_string($row['before_json']) ? json_decode($row['before_json'], true) : null;
            $after = is_string($row['after_json']) ? json_decode($row['after_json'], true) : null;
            $items[] = [
                'id' => (int) $row['id'],
                'actor' => $row['username'] !== null ? (string) $row['username'] : 'system',
                'action' => (string) $row['action'],
                'targetType' => (string) $row['target_type'],
                'targetId' => $row['target_id'] !== null ? (string) $row['target_id'] : null,
                'before' => is_array($before) ? $before : null,
                'after' => is_array($after) ? $after : null,
                'clientIp' => $row['client_ip'] !== null ? (string) $row['client_ip'] : null,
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
}
