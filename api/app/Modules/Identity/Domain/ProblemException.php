<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use RuntimeException;

final class ProblemException extends RuntimeException
{
    /**
     * @param  list<array{field: string, message: string}>|null  $violations
     */
    public function __construct(
        public readonly int $httpStatus,
        public readonly string $problemCode,
        public readonly string $title,
        string $detail,
        public readonly string $typeUri = 'urn:nata-raksa:problem:general',
        public readonly bool $retryable = false,
        public readonly ?int $currentRevision = null,
        public readonly ?string $reviewId = null,
        public readonly ?array $violations = null,
    ) {
        parent::__construct($detail, $httpStatus);
    }

    public static function unauthorized(string $detail = 'Sesi tidak valid atau telah berakhir.'): self
    {
        return new self(
            401,
            'SESSION_EXPIRED',
            'Autentikasi diperlukan',
            $detail,
            'urn:nata-raksa:problem:session-expired',
            false
        );
    }

    public static function forbidden(string $detail = 'Akses tidak diizinkan untuk mandat dan cakupan ini.', string $code = 'FORBIDDEN'): self
    {
        return new self(
            403,
            $code,
            'Akses ditolak',
            $detail,
            'urn:nata-raksa:problem:forbidden',
            false
        );
    }

    public static function notFound(string $detail = 'Sumber daya tidak ditemukan dalam cakupan Anda.'): self
    {
        return new self(
            404,
            'NOT_FOUND',
            'Tidak ditemukan',
            $detail,
            'urn:nata-raksa:problem:not-found',
            false
        );
    }

    public static function conflict(string $code, string $detail, ?int $currentRevision = null): self
    {
        return new self(
            409,
            $code,
            'Konflik keadaan',
            $detail,
            'urn:nata-raksa:problem:'.strtolower(str_replace('_', '-', $code)),
            $code === 'DUPLICATE_IN_PROGRESS',
            $currentRevision
        );
    }

    /**
     * @param  list<array{field: string, message: string}>  $violations
     */
    public static function validation(string $detail, array $violations = []): self
    {
        return new self(
            422,
            'VALIDATION_FAILED',
            'Masukan tidak valid',
            $detail,
            'urn:nata-raksa:problem:validation-failed',
            false,
            null,
            null,
            $violations === [] ? null : $violations
        );
    }

    public static function badRequest(string $detail, string $code = 'BAD_REQUEST'): self
    {
        return new self(
            400,
            $code,
            'Permintaan tidak sah',
            $detail,
            'urn:nata-raksa:problem:bad-request',
            false
        );
    }
}
