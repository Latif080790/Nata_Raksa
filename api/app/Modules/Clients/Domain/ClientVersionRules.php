<?php

declare(strict_types=1);

namespace App\Modules\Clients\Domain;

final class ClientVersionRules
{
    public static function normalizeUiLocale(string $dbLocale): string
    {
        return match (strtolower(trim($dbLocale))) {
            'en', 'en_us', 'en-us' => 'en_US',
            default => 'id_ID',
        };
    }

    public static function resolveDualSignatureState(?string $owSignedBy, ?string $pkSignedBy): string
    {
        if ($owSignedBy !== null && $pkSignedBy !== null) {
            return 'active';
        }
        if ($owSignedBy !== null || $pkSignedBy !== null) {
            return 'partially_signed';
        }

        return 'draft';
    }
}
