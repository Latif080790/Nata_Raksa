<?php

declare(strict_types=1);

namespace App\Modules\Service\Http;

use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Identity\Http\AuthenticateSessionMiddleware;
use App\Modules\Service\Application\ServiceOperationsService;
use App\Modules\Service\Application\TicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TicketController
{
    public function __construct(
        private readonly TicketService $ticketService,
        private readonly ServiceOperationsService $operationsService,
    ) {}

    public function createTicket(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'site_id',
            'symptom',
            'impact',
            'asset_id',
            'attachment_ids',
            'observed_at',
        ]);

        $result = $this->ticketService->createTicket(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function listTickets(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $page = $this->ticketService->listTickets(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            siteIdRaw: $request->query('site_id') !== null ? (string) $request->query('site_id') : null,
            q: $request->query('q') !== null ? (string) $request->query('q') : null,
            state: $request->query('state') !== null ? (string) $request->query('state') : null,
            cursor: $request->query('cursor') !== null ? (string) $request->query('cursor') : null,
            limitRaw: $request->query('limit'),
        );

        return new JsonResponse($page, 200, ['Cache-Control' => 'no-store']);
    }

    public function getTicket(Request $request, string $ticketId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $ticket = $this->ticketService->getTicket(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            ticketIdRaw: $ticketId,
        );

        return new JsonResponse($ticket, 200, ['Cache-Control' => 'no-store']);
    }

    public function pendingMessages(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $page = $this->operationsService->pendingMessages(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            cursor: $request->query('cursor') !== null ? (string) $request->query('cursor') : null,
            limitRaw: $request->query('limit'),
        );

        return new JsonResponse($page, 200, ['Cache-Control' => 'no-store']);
    }

    public function verifySender(Request $request, string $messageId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'site_id',
            'contact_id',
            'evidence_id',
        ]);

        $result = $this->operationsService->verifySender(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            messageIdRaw: $messageId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function mergeTickets(Request $request, string $ticketId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision',
            'duplicate_id',
            'duplicate_revision',
            'reason',
        ]);

        $result = $this->operationsService->mergeTickets(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            ticketIdRaw: $ticketId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function retryMessage(Request $request, string $eventId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['reason']);

        $result = $this->operationsService->retryMessage(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            eventIdRaw: $eventId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function triage(Request $request, string $ticketId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision',
            'priority',
            'pic_id',
            'reason',
            'inspection_needed',
        ]);

        $result = $this->operationsService->triage(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            ticketIdRaw: $ticketId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function resolveTicket(Request $request, string $ticketId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision',
            'reason',
        ]);

        $result = $this->operationsService->resolveTicket(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            ticketIdRaw: $ticketId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function approveSla(Request $request, string $termsId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision',
            'proof_id',
            'setting_id',
        ]);

        $result = $this->operationsService->approveSla(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            termsIdRaw: $termsId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function recordTime(Request $request, string $ticketId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'event',
            'occurred_at',
            'note',
        ]);

        $result = $this->operationsService->recordTime(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            ticketIdRaw: $ticketId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function timeline(Request $request, string $ticketId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $page = $this->operationsService->timeline(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            ticketIdRaw: $ticketId,
            cursor: $request->query('cursor') !== null ? (string) $request->query('cursor') : null,
            limitRaw: $request->query('limit'),
        );

        return new JsonResponse($page, 200, ['Cache-Control' => 'no-store']);
    }

    public function pause(Request $request, string $ticketId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'clock',
            'started_at',
            'ended_at',
            'reason',
            'proof_id',
        ]);

        $result = $this->operationsService->pause(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            ticketIdRaw: $ticketId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function reviewPause(Request $request, string $pauseId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'decision',
            'ended_at',
            'reason',
        ]);

        $result = $this->operationsService->reviewPause(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            pauseIdRaw: $pauseId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function escalate(Request $request, string $ticketId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['reason']);

        $result = $this->operationsService->escalate(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            ticketIdRaw: $ticketId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function claimWarranty(Request $request, string $ticketId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'original_wo_id',
            'asset_id',
            'point',
            'proof_id',
        ]);

        $result = $this->operationsService->claimWarranty(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            ticketIdRaw: $ticketId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function warrantyDecision(Request $request, string $claimId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'decision',
            'reason',
            'proof_id',
        ]);

        $result = $this->operationsService->warrantyDecision(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            claimIdRaw: $claimId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }
}
