<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

final readonly class MandateContext
{
    public function __construct(
        public string $mandateId,
        public string $personId,
        public string $roleCode,
        public string $action,
        public string $siteId,
        public string $clientId,
        public string $branchId,
        public string $expiresAt,
    ) {}
}
