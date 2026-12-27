<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

final readonly class SessionContext
{
    public function __construct(
        public string $sessionId,
        public string $loginId,
        public string $personId,
        public string $personName,
        public bool $mfaVerified,
        public string $rawTokenHash,
    ) {}
}
