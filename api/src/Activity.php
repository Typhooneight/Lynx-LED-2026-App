<?php
declare(strict_types=1);

namespace Lynx;

use PDO;

final class Activity
{
    /** @param array<string, mixed>|null $detail */
    public static function log(
        string $action,
        ?string $actorUserId = null,
        ?string $deviceId = null,
        ?array $detail = null
    ): void {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO activity_log
                (id, created_at, actor_user_id, device_id, action, detail_json, ip, user_agent)
             VALUES
                (:id, :created_at, :actor_user_id, :device_id, :action, :detail_json, :ip, :user_agent)'
        );
        $stmt->execute([
            ':id' => Uuid::v4(),
            ':created_at' => (int) round(microtime(true) * 1000),
            ':actor_user_id' => $actorUserId,
            ':device_id' => $deviceId,
            ':action' => $action,
            ':detail_json' => $detail === null ? null : json_encode($detail, JSON_UNESCAPED_SLASHES),
            ':ip' => Request::clientIp(),
            ':user_agent' => Request::userAgent(),
        ]);
    }
}
