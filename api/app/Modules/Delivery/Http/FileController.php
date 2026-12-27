<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Http;

use App\Modules\Delivery\Application\PrivateFileService;
use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Identity\Http\AuthenticateSessionMiddleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class FileController
{
    public function __construct(
        private readonly PrivateFileService $fileService,
    ) {}

    public function upload(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $result = $this->fileService->upload(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            siteIdRaw: $request->input('site_id') !== null ? (string) $request->input('site_id') : null,
            purpose: $request->input('purpose') !== null ? (string) $request->input('purpose') : null,
            expectedSha256: $request->input('sha256') !== null ? (string) $request->input('sha256') : null,
            file: $request->file('file'),
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function fileStatus(Request $request, string $fileId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $status = $this->fileService->fileStatus(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            fileIdRaw: $fileId,
        );

        return new JsonResponse($status, 200, ['Cache-Control' => 'no-store']);
    }

    public function openEvidence(Request $request, string $fileId): Response
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $content = $this->fileService->openEvidence(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            fileIdRaw: $fileId,
        );

        return new Response($content['bytes'], 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) strlen($content['bytes']),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function listTicketAttachments(Request $request, string $ticketId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $projection = $this->fileService->listTicketAttachments(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            ticketIdRaw: $ticketId,
        );

        return new JsonResponse($projection, 200, ['Cache-Control' => 'no-store']);
    }
}
