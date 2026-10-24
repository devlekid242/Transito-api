<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AuditLog;

interface AuditLoggerInterface
{
    public function record(
        string $action,
        ?string $targetType = null,
        ?string $targetId = null,
        ?array $before = null,
        ?array $after = null,
        array $metadata = [],
        ?string $actorType = null,
        ?int $actorId = null,
    ): AuditLog;
}
