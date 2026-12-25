<?php

declare(strict_types=1);

namespace CampusCart\Core;

use PDO;

final class AuditLogger
{
    /**
     * @param array<string, mixed>|null $details
     */
    public static function log(
        PDO $pdo,
        ?int $actorUserId,
        string $action,
        string $entityType,
        ?int $entityId = null,
        ?array $details = null,
        ?string $ipAddress = null
    ): void {
        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, details_json, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $actorUserId,
            $action,
            $entityType,
            $entityId,
            $details !== null ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            $ipAddress,
        ]);
    }
}
