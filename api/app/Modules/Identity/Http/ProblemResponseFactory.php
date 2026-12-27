<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http;

use App\Modules\Identity\Domain\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

final class ProblemResponseFactory
{
    public static function fromException(ProblemException $exception, ?string $traceId = null): JsonResponse
    {
        $payload = [
            'type' => $exception->typeUri,
            'title' => $exception->title,
            'status' => $exception->httpStatus,
            'code' => $exception->problemCode,
            'detail' => $exception->getMessage(),
            'trace_id' => $traceId ?? (string) Str::uuid(),
            'retryable' => $exception->retryable,
        ];

        if ($exception->currentRevision !== null) {
            $payload['current_revision'] = $exception->currentRevision;
        }
        if ($exception->reviewId !== null) {
            $payload['review_id'] = $exception->reviewId;
        }
        if ($exception->violations !== null) {
            $payload['violations'] = $exception->violations;
        }

        return new JsonResponse(
            data: $payload,
            status: $exception->httpStatus,
            headers: [
                'Content-Type' => 'application/problem+json',
                'Cache-Control' => 'no-store',
            ]
        );
    }

    public static function internalError(?string $traceId = null): JsonResponse
    {
        return new JsonResponse(
            data: [
                'type' => 'urn:nata-raksa:problem:internal-error',
                'title' => 'Kesalahan internal server',
                'status' => 500,
                'code' => 'INTERNAL_ERROR',
                'detail' => 'Permintaan tidak dapat diselesaikan. Gunakan trace_id untuk penelusuran internal.',
                'trace_id' => $traceId ?? (string) Str::uuid(),
                'retryable' => false,
            ],
            status: 500,
            headers: [
                'Content-Type' => 'application/problem+json',
                'Cache-Control' => 'no-store',
            ]
        );
    }
}
